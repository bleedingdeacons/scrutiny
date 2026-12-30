<?php

declare(strict_types=1);

namespace Scrutiny\Privacy;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use WP_Post;
use function __;
use function add_action;
use function get_post_meta;
use function get_post_type;
use function is_admin;
use function sanitize_text_field;
use function wp_is_post_autosave;
use function wp_is_post_revision;
use function wp_json_encode;
use function wp_slash;

/**
 * Group Fields Obscurer
 *
 * Obscures and write-protects TSML's nine named-contact fields
 * (contact_1_name … contact_3_phone) on the meeting and group edit
 * screens.
 *
 * Unlike the member ACF fields, these are plain WordPress postmeta
 * rendered by TSML's own meta box. The obscurer therefore works in
 * two layers:
 *
 *  1. Admin UI (admin_footer-post{,-new}.php) — adjusts each input
 *     based on the current user's tier:
 *
 *       EDIT → no changes, full access.
 *       VIEW → mark inputs readonly and show a "read-only" banner.
 *       NONE → replace each input's value with a masked placeholder
 *              AND mark readonly, so users see obscured previews
 *              but cannot edit them.
 *
 *     Masked values are injected from PHP at render time, late enough
 *     that TSML's meta box has already rendered.
 *
 *  2. Save hook (post_updated, priority 1) — puts the stored values
 *     back into $_POST before TSML's own handler reads it, so neither
 *     the masked previews nor any DOM tampering (editing masked values,
 *     re-enabling readonly inputs, forging a hidden field) can commit
 *     changes.
 *
 *     post_updated, not save_post_*: TSML saves on post_updated, which
 *     WordPress fires first, so a save_post_* hook runs after the
 *     contacts have already been written.
 *
 *     Put back, not removed: TSML deletes the meta of any contact field
 *     missing from $_POST, so stripping them would erase the contacts.
 *
 * The save hook must register in every request (admin, REST, WP-CLI)
 * because post_updated fires wherever a post is saved. The admin UI
 * hook only fires on admin page loads, so it's cheap to register
 * there unconditionally.
 */
final class GroupFieldsObscurer
{
    /**
     * The protected contact fields are on both post types: TSML renders the
     * same contact meta box on the meeting and group edit screens.
     */
    public function __construct(
        private readonly PersonalDataPolicy $policy,
        private readonly string $meetingPostType,
        private readonly string $groupPostType,
    ) {
    }

    public function register(): void
    {
        // Save-time restore: always active, and ahead of TSML's own
        // post_updated handler, which runs at the default priority.
        add_action('post_updated', [$this, 'restoreProtectedFields'], 1, 2);

        // Admin UI mask/lock: admin-only.
        if (is_admin()) {
            add_action('admin_footer-post.php', [$this, 'emitAdminUi']);
            add_action('admin_footer-post-new.php', [$this, 'emitAdminUi']);
        }
    }

    // ─── Save hook ────────────────────────────────────────────────────

    /**
     * Make the submission say what is already stored in every protected
     * field, as if the user had left them alone.
     *
     * The values come from wherever TSML is about to write them, so its
     * write changes nothing; see {@see self::contactsBeingSaved()}.
     */
    public function restoreProtectedFields(int $postId, WP_Post $post): void
    {
        if (!in_array($post->post_type, [$this->meetingPostType, $this->groupPostType], true)) {
            return;
        }
        if (wp_is_post_autosave($postId) || wp_is_post_revision($postId)) {
            return;
        }
        $fields = PersonalDataFields::protectedContactFields();
        // A save with no TSML form behind it (quick edit, cron, REST, another
        // plugin's wp_update_post) writes no contacts, so there is nothing to
        // guard. A form without the fields still counts: leaving one out is
        // how TSML is told to delete it.
        if (!isset($_POST['tsml_nonce']) && array_intersect_key($_POST, array_flip($fields)) === []) {
            return;
        }
        if ($this->policy->currentUserCanEdit()) {
            return;
        }

        $sourceId = $this->contactsBeingSaved($postId);
        foreach ($fields as $field) {
            $stored = (string) get_post_meta($sourceId, $field, true);
            if ($stored === '') {
                unset($_POST[$field]);
            } else {
                // $_POST is slashed, and update_post_meta() unslashes.
                $_POST[$field] = wp_slash($stored);
            }
        }
    }

    /**
     * The post whose contacts this submission should end up with.
     *
     * TSML writes the form's contacts to the group named in the form. When
     * that group exists it keeps its own, so moving a meeting into it does
     * not copy the old group's contacts over the top. Otherwise (a new or
     * renamed group, or a meeting leaving its group) the contacts are the
     * ones the edit screen was opened with, and they move with the meeting.
     */
    private function contactsBeingSaved(int $postId): int
    {
        $name = $_POST['group'] ?? '';
        if (is_string($name) && $name !== '' && ($_POST['group_status'] ?? '') !== 'meeting') {
            $groupId = $this->groupNamed($name);
            if ($groupId > 0) {
                return $groupId;
            }
        }

        return $this->resolveContactSourceId($postId);
    }

    /**
     * The group TSML will pick for this name, or 0 if it will make a new one.
     *
     * The same query, on the name cleaned the same way, as TSML's own save
     * handler. get_posts() would not do: it filters by status, and TSML does
     * not.
     */
    private function groupNamed(string $submitted): int
    {
        global $wpdb;

        $name = stripslashes(stripslashes(sanitize_text_field($submitted)));

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title = %s ORDER BY ID LIMIT 1",
            $this->groupPostType,
            $name
        ));
    }

    // ─── Admin UI hook ────────────────────────────────────────────────

    public function emitAdminUi(): void
    {
        // EDIT users have full access — nothing to lock, nothing to mask.
        if ($this->policy->currentUserCanEdit()) {
            return;
        }

        global $post_type;
        if (!in_array($post_type, [$this->meetingPostType, $this->groupPostType], true)) {
            return;
        }

        $protectedFields = PersonalDataFields::protectedContactFields();
        if (empty($protectedFields)) {
            return;
        }

        // Users who can view but not edit see readonly inputs with their
        // real values. Users who can do neither see readonly inputs with
        // masked placeholders computed server-side.
        //
        // IMPORTANT: TSML stores the nine named-contact fields on the
        // linked *group* post (pointed to by the meeting's `group_id`
        // meta), not on the meeting itself. Fall back to the meeting
        // post for standalone meetings that aren't part of a group.
        $canView = $this->policy->currentUserCanView();
        $maskedValues = [];
        if (!$canView) {
            $postId = $this->resolvePostId();
            if ($postId > 0) {
                $sourceId = $this->resolveContactSourceId($postId);
                foreach ($protectedFields as $field) {
                    $raw = $sourceId > 0
                        ? (string) get_post_meta($sourceId, $field, true)
                        : '';
                    $maskedValues[$field] = $this->policy->maskContactField($raw);
                }
            }
        }

        $bannerText = $canView
            ? __('Named contact fields are read-only.', 'scrutiny')
            : __('Named contact fields are hidden. Contact an administrator for access.', 'scrutiny');

        $this->renderCss();
        $this->renderJs($protectedFields, $maskedValues, $bannerText, !$canView);
    }

    /**
     * Resolve the post being edited. $GLOBALS['post'] isn't always
     * set by the time admin_footer fires on every WP version, so we
     * also fall back to $_GET['post'] (post.php).
     */
    private function resolvePostId(): int
    {
        global $post;
        if ($post instanceof WP_Post && $post->ID > 0) {
            return (int) $post->ID;
        }
        if (isset($_GET['post'])) {
            $id = (int) $_GET['post'];
            if ($id > 0) {
                return $id;
            }
        }
        return 0;
    }

    /**
     * Resolve where contact meta actually lives for the post being
     * edited.
     *
     *   Meeting post: read from its linked group (group_id meta). If
     *                 the meeting isn't part of a group, read from the
     *                 meeting itself as a fallback.
     *   Group post:   read from the group itself (it IS the source).
     */
    private function resolveContactSourceId(int $postId): int
    {
        $postType = get_post_type($postId);
        if ($postType === $this->groupPostType) {
            return $postId;
        }
        // A meeting (or anything else that reached us)
        $groupId = (int) get_post_meta($postId, 'group_id', true);
        return $groupId > 0 ? $groupId : $postId;
    }

    private function renderCss(): void
    {
        echo <<<'HTML'
            <style id="scrutiny-tsml-style">
                .scrutiny-tsml-locked input[type="text"],
                .scrutiny-tsml-locked input[type="email"],
                .scrutiny-tsml-locked input[type="tel"],
                .scrutiny-tsml-locked input:not([type]) {
                    background-color: #f0f0f1 !important;
                    color: #50575e !important;
                    cursor: not-allowed;
                }
                .scrutiny-tsml-banner {
                    margin: 0 0 10px;
                    padding: 6px 10px;
                    background: #fff8e5;
                    border-left: 3px solid #dba617;
                    font-style: italic;
                    color: #50575e;
                }
            </style>
        HTML;
    }

    /**
     * @param string[]              $fields
     * @param array<string, string> $masked field => masked preview
     */
    private function renderJs(array $fields, array $masked, string $banner, bool $applyMask): void
    {
        $fieldsJson = wp_json_encode($fields);
        $maskedJson = wp_json_encode((object) $masked);
        $bannerJson = wp_json_encode($banner);
        $applyMaskJs = $applyMask ? 'true' : 'false';

        echo <<<HTML
            <script id="scrutiny-tsml-script">
            (function () {
                var FIELDS = {$fieldsJson};
                var MASKED = {$maskedJson};
                var APPLY_MASK = {$applyMaskJs};
                var BANNER = {$bannerJson};

                function findInput(name) {
                    var box = document.getElementById("group");
                    var el = box ? box.querySelector('input[name="' + name + '"]') : null;
                    if (el) { return el; }
                    return document.querySelector('input[name="' + name + '"]');
                }

                function applyMaskTo(el, name) {
                    if (!APPLY_MASK) { return; }
                    if (!Object.prototype.hasOwnProperty.call(MASKED, name)) { return; }
                    var target = MASKED[name];
                    if (el.value !== target) {
                        el.value = target;
                        // Mirror onto the attribute so browsers that
                        // snapshot `defaultValue` reflect the masked state.
                        el.setAttribute("value", target);
                    }
                }

                function lockField(el, name) {
                    applyMaskTo(el, name);
                    el.readOnly = true;
                    el.setAttribute("aria-readonly", "true");
                    el.classList.add("scrutiny-tsml-locked");
                    if (el.parentNode) {
                        el.parentNode.classList.add("scrutiny-tsml-locked");
                    }

                    // Sticky mask: if anything else (TSML's own JS, an
                    // ajax hydrator, autocomplete, the user pasting)
                    // changes the value, force it back.
                    if (APPLY_MASK && !el.__scrutinyTsmlBound) {
                        el.__scrutinyTsmlBound = true;
                        var reapply = function () { applyMaskTo(el, name); };
                        el.addEventListener("input", reapply);
                        el.addEventListener("change", reapply);
                        el.addEventListener("focus", reapply);
                        // MutationObserver catches JS-driven .value = "…" changes.
                        try {
                            var mo = new MutationObserver(function () { reapply(); });
                            mo.observe(el, { attributes: true, attributeFilter: ["value"] });
                        } catch (e) { /* no-op */ }
                    }
                }

                function lockAll() {
                    FIELDS.forEach(function (name) {
                        var el = findInput(name);
                        if (!el) { return; }
                        lockField(el, name);
                    });

                    var box = document.getElementById("group");
                    var inside = box ? box.querySelector(".inside") : null;
                    if (inside && BANNER && !inside.querySelector(".scrutiny-tsml-banner")) {
                        var note = document.createElement("p");
                        note.className = "scrutiny-tsml-banner";
                        note.textContent = BANNER;
                        inside.insertBefore(note, inside.firstChild);
                    }
                }

                if (document.readyState === "loading") {
                    document.addEventListener("DOMContentLoaded", lockAll);
                } else {
                    lockAll();
                }
                // Run again after a short delay to beat any late
                // hydration that might populate inputs after
                // DOMContentLoaded.
                setTimeout(lockAll, 250);
                setTimeout(lockAll, 1000);
            })();
            </script>
        HTML;
    }
}
