<?php

declare(strict_types=1);

namespace Scrutiny\Tests\Unit\Privacy;

use BleedingDeacons\WpMocks\Doubles\FakeWpdb;
use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Functions;
use Scrutiny\Privacy\GroupFieldsObscurer;
use Scrutiny\Privacy\PersonalDataPolicy;
use WP_Post;

/*
 * Tests for GroupFieldsObscurer — the $_POST restore on save and the admin
 * mask/lock UI emission.
 */

covers(GroupFieldsObscurer::class);

function groupObscurer(): GroupFieldsObscurer
{
    return new GroupFieldsObscurer(new PersonalDataPolicy(), 'tsml_meeting', 'tsml_group');
}

/**
 * Run emitAdminUi with $post_type and the edited post's ID/$_GET set up,
 * capturing everything it echoes.
 */
function captureGroupAdminUi(string $postType, int $postId): string
{
    global $post_type, $post;
    $post_type = $postType;
    $post = null;
    $_GET['post'] = (string) $postId;

    ob_start();
    try {
        groupObscurer()->emitAdminUi();
    } finally {
        $output = (string) ob_get_clean();
    }

    return $output;
}

/** The fixed placeholder as wp_json_encode() writes it: \uXXXX-escaped. */
function encodedPlaceholder(): string
{
    return trim((string) json_encode(PersonalDataPolicy::FIXED_PLACEHOLDER), '"');
}

beforeEach(function () {
    $GLOBALS['scrutiny_test_capabilities'] = [];
    $GLOBALS['scrutiny_test_post_meta'] = [];
    $GLOBALS['scrutiny_test_actions'] = [];

    // protectedContactFields()'s two filters pass through unchanged (Brain
    // Monkey's apply_filters returns the value it was handed), so the default
    // set of six contact fields is used.
    //
    // __() and wp_json_encode() are real pass-through stubs in wp-mocks, so
    // neither needs standing in for here any more.
});

afterEach(function () {
    $_POST = [];
    $_GET = [];
});

// ─── register ──────────────────────────────────────────────────
describe('register', function () {
    it('always wires the save guard, and the admin UI when in admin', function () {
        WpState::$isAdmin = true;

        groupObscurer()->register();

        expect(array_column($GLOBALS['scrutiny_test_actions'], 'hook'))->toContain(
            'post_updated',
            'admin_footer-post.php',
            'admin_footer-post-new.php',
        );
    });

    it('skips the admin UI hooks outside admin', function () {
        WpState::$isAdmin = false;

        groupObscurer()->register();

        expect(array_column($GLOBALS['scrutiny_test_actions'], 'hook'))
            ->toContain('post_updated')
            ->not->toContain('admin_footer-post.php');
    });

    it('guards the save before TSML reads the form', function () {
        // TSML saves contacts on post_updated at the default priority, and
        // WordPress fires that before any save_post_* hook: a guard on
        // save_post_* runs once the contacts are already overwritten.
        groupObscurer()->register();

        $save = array_values(array_filter(
            $GLOBALS['scrutiny_test_actions'],
            static fn (array $action): bool => !str_starts_with($action['hook'], 'admin_footer'),
        ));

        expect(array_column($save, 'hook'))->toBe(['post_updated'])
            ->and($save[0]['priority'])->toBeLessThan(10);
    });
});

// ─── restoreProtectedFields ────────────────────────────────────
describe('restoreProtectedFields', function () {
    beforeEach(function () {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wpdb']->var = null; // No group has the submitted name.

        // Meeting 5 belongs to group 9, which holds the contacts.
        $GLOBALS['scrutiny_test_post_meta'][5]['group_id'] = 9;
        $GLOBALS['scrutiny_test_post_meta'][9] = [
            'contact_1_email' => 'pat@example.org',
            'contact_1_phone' => '01170000000',
        ];

        $this->meeting = new WP_Post(['ID' => 5, 'post_type' => 'tsml_meeting']);
        $this->form = [
            'tsml_nonce'      => 'n',
            'group_status'    => 'group',
            'group'           => 'Tuesday Group',
            'contact_1_name'  => 'Pat',
            'contact_1_email' => PersonalDataPolicy::FIXED_PLACEHOLDER,
            'contact_1_phone' => PersonalDataPolicy::FIXED_PLACEHOLDER,
            'post_title'      => 'kept',
        ];
    });

    it('puts the stored contacts back over the masked ones', function () {
        $GLOBALS['wpdb']->var = '9';
        $_POST = $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        // Present, not merely unmasked: TSML deletes the meta of a contact
        // field the form leaves out.
        expect($_POST)
            ->contact_1_email->toBe('pat@example.org')
            ->contact_1_phone->toBe('01170000000')
            ->contact_1_name->toBe('Pat')
            ->post_title->toBe('kept');
    });

    it('restores a protected field left out of the form', function () {
        $GLOBALS['wpdb']->var = '9';
        $_POST = array_diff_key($this->form, ['contact_1_email' => true, 'contact_1_phone' => true]);

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST)
            ->contact_1_email->toBe('pat@example.org')
            ->contact_1_phone->toBe('01170000000');
    });

    it('refuses a forged value for a field with nothing stored', function () {
        $GLOBALS['wpdb']->var = '9';
        $_POST = ['contact_2_email' => 'forged@example.com'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST)->not->toHaveKey('contact_2_email');
    });

    it('keeps the contacts of an existing group the meeting moves to', function () {
        $GLOBALS['scrutiny_test_post_meta'][20]['contact_1_email'] = 'sam@example.org';
        $GLOBALS['wpdb']->var = '20';
        $_POST = ['group' => 'Friday Group'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST['contact_1_email'])->toBe('sam@example.org')
            ->and($_POST)->not->toHaveKey('contact_1_phone');
    });

    it('carries the contacts to a new or renamed group', function () {
        $_POST = ['group' => 'Tuesday Group (new name)'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST['contact_1_email'])->toBe('pat@example.org');
    });

    it('carries the contacts to a meeting leaving its group', function () {
        $GLOBALS['wpdb']->var = '20';
        $_POST = ['group_status' => 'meeting'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        // TSML ignores the group name when the form says "individual meeting".
        expect($_POST['contact_1_email'])->toBe('pat@example.org')
            ->and($GLOBALS['wpdb']->queries)->toBe([]);
    });

    it('uses the meeting itself when it has no group', function () {
        $GLOBALS['scrutiny_test_post_meta'][6]['contact_1_email'] = 'alone@example.org';
        $_POST = ['group' => ''] + $this->form;

        groupObscurer()->restoreProtectedFields(6, new WP_Post(['ID' => 6, 'post_type' => 'tsml_meeting']));

        expect($_POST['contact_1_email'])->toBe('alone@example.org');
    });

    it('looks the group up by the name TSML will use', function () {
        // $_POST arrives slashed; TSML unslashes before it searches.
        $_POST = ['group' => "Pat\\'s Group"] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($GLOBALS['wpdb']->queries[0])
            ->toContain("post_title = 'Pat's Group'")
            ->toContain("post_type = 'tsml_group'");
    });

    it('leaves $_POST untouched for a user who can edit', function () {
        $GLOBALS['scrutiny_test_capabilities'][PersonalDataPolicy::EDIT_CAPABILITY] = true;

        $_POST = ['contact_1_email' => 'new@example.com'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST['contact_1_email'])->toBe('new@example.com');
    });

    it('protects the contacts from a user who can only view them', function () {
        $GLOBALS['scrutiny_test_capabilities'][PersonalDataPolicy::VIEW_CAPABILITY] = true;
        $_POST = ['contact_1_email' => 'changed@example.com'] + $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST['contact_1_email'])->toBe('pat@example.org');
    });

    it('skips autosaves and revisions', function () {
        // WordPress answers with the autosave's own post ID, not a bare true —
        // and wp-mocks types the stub int|false to match, so that is what a
        // "yes, this is an autosave" answer has to look like.
        Functions\when('wp_is_post_autosave')->justReturn(9001);

        $_POST = $this->form;

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST)->toBe($this->form);
    });

    it('ignores other post types', function () {
        // TSML updates the location from inside the same save.
        $_POST = $this->form;

        groupObscurer()->restoreProtectedFields(7, new WP_Post(['ID' => 7, 'post_type' => 'tsml_location']));

        expect($_POST)->toBe($this->form);
    });

    it('ignores a save with no contact form behind it', function () {
        $_POST = ['post_title' => 'Quick edit'];

        groupObscurer()->restoreProtectedFields(5, $this->meeting);

        expect($_POST)->toBe(['post_title' => 'Quick edit']);
    });
});

// ─── emitAdminUi ───────────────────────────────────────────────
describe('emitAdminUi', function () {
    it('outputs nothing for an editor', function () {
        $GLOBALS['scrutiny_test_capabilities'][PersonalDataPolicy::EDIT_CAPABILITY] = true;

        expect(captureGroupAdminUi('tsml_group', 5))->toBe('');
    });

    it('outputs nothing on an unsupported post type', function () {
        expect(captureGroupAdminUi('post', 5))->toBe('');
    });

    it('shows a read-only banner for a view-only user', function () {
        $GLOBALS['scrutiny_test_capabilities'][PersonalDataPolicy::VIEW_CAPABILITY] = true;

        expect(captureGroupAdminUi('tsml_group', 5))->toContain(
            'scrutiny-tsml-style',
            'scrutiny-tsml-script',
            'Named contact fields are read-only.',
            // View-only users see real values, so masking is off.
            'var APPLY_MASK = false;',
        );
    });

    it('masks values for a user with no access', function () {
        // A group post: contact meta lives on the group itself.
        $GLOBALS['scrutiny_test_post_meta'][5]['contact_1_email'] = 'secret@example.com';

        WpState::addPost(5, ['post_type' => 'tsml_group']);

        expect(captureGroupAdminUi('tsml_group', 5))
            ->toContain('Named contact fields are hidden.', 'var APPLY_MASK = true;')
            // The masked preview, not the real value, is embedded.
            // wp_json_encode escapes the bullet placeholder to its \uXXXX
            // unicode form.
            ->toContain(encodedPlaceholder())
            ->not->toContain('secret@example.com');
    });

    it('reads contact meta from the linked group for a meeting', function () {
        // Meeting 5 points at group 9 via group_id meta; the masked values are
        // read from the group, not the meeting.
        $GLOBALS['scrutiny_test_post_meta'][5]['group_id'] = '9';
        $GLOBALS['scrutiny_test_post_meta'][9]['contact_1_email'] = 'secret@example.com';

        WpState::addPost(5, ['post_type' => 'tsml_meeting']);

        expect(captureGroupAdminUi('tsml_meeting', 5))
            ->toContain('var APPLY_MASK = true;', encodedPlaceholder());
    });
});
