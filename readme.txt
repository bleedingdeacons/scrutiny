=== Scrutiny ===
Contributors: thebleedingdeacons
Tags: audit, gdpr, privacy, logging, unity
Requires at least: 6.0
Tested up to: 7.1.1
Stable tag: 2.7.2
Build date: 2026/12/31 01:28:50
Requires PHP: 8.5
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

GDPR-compliant audit logging and personal data obscuring for Unity. Required by Amber.

== Description ==

**GDPR-compliant audit logging and personal data obscuring for Unity.**

Scrutiny is a WordPress plugin that hooks into the Unity plugin ecosystem to provide a tamper-evident audit trail of who accessed or changed personal data, and to mask that data in the admin UI for users who lack explicit clearance.

It is a required dependency of the **Amber** plugin and must be loaded before it.

**Key features:**

= Audit Logging =

Every access or change to a personal data field is recorded in a dedicated database table. Log entries contain:

| Column | Description |
|---|---|
| `action` | `view`, `create`, `update`, or `delete` |
| `entity_type` | `member`, `group`, or `meeting` |
| `entity_id` | WordPress post ID of the entity |
| `field_name` | Logical field name (e.g. `personal-email`) |
| `detail` | Human-readable context (e.g. `Value changed`) |
| `user_id` | WordPress user ID of the acting user |
| `user_login` | Username at the time of the event |
| `ip_address` | Anonymised IP (last IPv4 octet / last 80 IPv6 bits zeroed) |
| `logged_at` | UTC timestamp |

**No raw personal data values are ever stored in the log.**

Many fields *are* recorded outright, none of them personal data — each names a service status, a public entity or a setting rather than the member. The "Every tracked member field" table below lists them one by one; the service roles are the ones worth calling out here: the responder-certification stage (e.g. `Changed to Certified`), the member's home group (e.g. `Assigned to Thursday Big Book`), their intergroup position (e.g. `Removed from Telephone Liaison Officer`) and whether they are their home group's GSR, named by that group. Knowing which stage, group or position is the whole point of auditing these fields. GSR is compared as the group the member is GSR for, not as the flag alone, so carrying the role to a new home group is logged even though no flag changed. Each entry says in words what happened: `Assigned to New` when a role is taken, `Changed from Old to New` when it moves, `Removed from Old` when it is given up. A group or position that no longer resolves is recorded as `#<id>` so the entry stays traceable.


#### Every tracked member field

`unity/member_changing` carries a before and an after, and every field Unity's
change tracker compares is now examined. Which ones record their value is a
judgement about the field, not about how interesting it is:

| Field | Recorded as | Why |
|---|---|---|
| Responder certification | `Changed to Certified` | Service status |
| Home group | `Assigned to Sunday Steps` | Public group |
| Intergroup position | `Assigned to Telephone Liaison Officer` | Public service post |
| GSR | `Assigned to Sunday Steps` | Service role, named by its group |
| Position rotation | `Changed to 2027-01-01`, or `Cleared` | Belongs to the post, not the person |
| 12th stepper | `Available for 12th-step calls` | Availability for service |
| Verified | `Marked as verified` | Decides who can use Link and Monitor |
| Has transport | `Has transport` | The service they can do |
| Availability | `Changed to Day, Weekends`, or `Cleared` | Availability for service |
| Telephone responder | `Available as a telephone responder` | Availability for service |
| Responder panellist | `Made a responder panellist` | Service role; a panellist can certify others |
| Assigned panellist | `Assigned to member #12` | Points at a person, so by ID rather than name |
| Show anonymous name | `Name shown publicly` / `Name hidden` | A yes or no that identifies nobody |
| Show member profile | `Profile shown publicly` / `Profile hidden` | As above |
| GDPR accepted | `Consent recorded` / `Consent revoked` | The central fact of a consent audit |
| Personal email | `Value changed` | Personal data |
| Mobile number | `Value changed` | Personal data |
| Area | `Value changed` | Coarse, but still where a named individual is |
| Accepts | `Value changed` | Reach reads this selection for gender matching |
| Anonymous profile | `Value changed` | Prose the member wrote; may hold anything |
| Meeting PO | `Value changed` | Typed `mixed`, and marked for removal upstream |

`Accepts` is an unordered checkbox set, so it is sorted before comparing and a
reordered-but-identical selection is not a change.

**Two fields are deliberately never logged.** The anonymous name is one:
renaming a member is not on its own an audit event, and a test pins that
decision so it cannot be reversed by accident. The updated timestamp is the
other, and it moves on every single save — auditing it would put a second,
empty row beside every real one.

#### Events tracked automatically

| Event | Hook | What is logged |
|---|---|---|
| Member edit form opened in admin | `current_screen` | Batch view of all personal data fields |
| Personal data ACF field loaded on frontend | `acf/load_value` | Per-field view (deduplicated per request) |
| Member fields changed | `unity/member_changing` | Individual field updates — see the table above |
| Responder certification changed | `unity/member_changing` | The new stage by name, e.g. `Changed to Certified` |
| Home group assigned, changed or removed | `unity/member_changing` | The group by name, e.g. `Changed from Thursday Big Book to Sunday Steps` |
| Intergroup position assigned, changed or removed | `unity/member_changing` | The position by name, e.g. `Assigned to Telephone Liaison Officer` |
| GSR taken, given up, or carried to a new home group | `unity/member_changing` | The group the role is held for, e.g. `Assigned to Thursday Big Book` |
| Member created holding any of those roles | `unity/member_created` | One entry per role, e.g. `Assigned to Sunday Steps` |
| Group contacts changed | `unity/group_changing` | Individual contact field updates |
| Meeting contacts changed | `unity/group_changing` | Individual contact field updates |
| Member permanently deleted | `before_delete_post` | Batch delete of all personal data fields, plus any role the member still held |
| Member moved to trash | `wp_trash_post` | Batch delete of all personal data fields, plus any role the member still held |

= Data Obscuring =

`DataObscurer` hooks into ACF field rendering to hide personal data from users who do not hold the `scrutiny_view_personal_data` capability.

| Field | Obscured format |
|---|---|
| Email | `j•••@e•••.com` |
| Phone | `•••••123` (last 3 digits visible) |
| Name | `J••• S•••` (first character of each word visible) |

Obscuring is applied via:

* `acf/format_value` — frontend field rendering.
* `acf/prepare_field` — admin edit form rendering (value cleared, obscured value shown as placeholder).
* `acf/update_value` — prevents an empty placeholder submission from wiping the stored value.

= TSML Contact Field Guard =

A separate guard protects the nine named-contact postmeta fields (`contact_1_name` … `contact_3_phone`) on the 12 Step Meeting List plugin's meeting and group edit screens. It reuses the same two Scrutiny capabilities:

| Tier | Capability | Behaviour |
|---|---|---|
| `EDIT` | `scrutiny_edit_personal_data` | Full access — no changes to the UI. |
| `VIEW` | `scrutiny_view_personal_data` | Real values visible, inputs marked read-only, save-guard keeps the stored values whatever is submitted. |
| `NONE` | (neither cap) | Values replaced with `•••••` placeholders, inputs read-only, save-guard keeps the stored values whatever is submitted. |

Because TSML stores the contact fields on the linked *group* post (not the meeting), the guard reads from `group_id` when rendering a meeting edit screen, falling back to the meeting itself for standalone meetings.

Everything else on the meeting edit screen — group linkage, website, group-level email/phone, Venmo/PayPal, district assignments, meeting notes, types, time, etc. — remains fully editable for anyone who can already edit meetings.

The protected field list is filterable:

```php
add_filter('scrutiny_tsml_protected_fields', fn() => ['contact_1_email']);
```

= Admin Audit Log UI =

A read-only **Audit Log** submenu page is added under the Intergroup menu, accessible only to `manage_options` users. It supports:

* Filtering by action, entity type, user, field name, and date range.
* Pagination (up to 200 entries per page).
* A nonce-protected **Purge** action to delete entries older than a configurable number of days.

= GDPR Audit History Field =

Scrutiny registers a `gdpr_audit_history` field type with Advanced Custom Fields. Add it to the member CPT's field group and the member's own edit screen shows the audit trail recorded against that member — who viewed, created, updated or called them, and when — without leaving the record.

It is display only: like ACF's own layout fields it renders no input, so nothing is posted, nothing is written to postmeta, and it is excluded from REST. Requires ACF; with ACF inactive the field type is simply never registered.

Four settings are available in the field group editor:

* **Record type** — which entity type to match (defaults to `member`; groups, meetings and positions work too).
* **Entries to show** — how many of the most recent entries to display, capped at 200. The full total is always shown alongside.
* **Limit to action** — show only `view` entries, only `update` entries, and so on.
* **Show IP addresses** — adds the truncated IP each entry was recorded from.

The field requires `manage_options`, the same capability as the Audit Log page, since it is the same data. Lower it with the `scrutiny_audit_history_capability` filter; users below the Audit Log page's own bar still see the table, but not the link through to it.

== Installation ==

1. Place the `scrutiny` folder in `wp-content/plugins/`.
2. Ensure the **Unity** plugin is installed and activated first.
3. Activate **Scrutiny** via the WordPress plugin screen.

On activation, Scrutiny will:

* Create the `{prefix}scrutiny_audit_log` database table.
* Grant the `scrutiny_view_personal_data` capability to the `administrator` role.
* Grant the `scrutiny_edit_personal_data` capability to the `administrator` role.
* Grant the `scrutiny_edit_responder_certification` capability to the `administrator` role.

> **Order matters.** Scrutiny hooks into `unity/loaded` at priority `5`, before Amber (priority `10`), so that data-obscuring filters are in place before any ACF fields are rendered.

== Frequently Asked Questions ==

= Where can I get support? =

Contact The Bleeding Deacons at thebleedingdeacons@gmail.com.

== Screenshots ==

1. Plugin admin settings page.

== Changelog ==

= 1.9.1 =
* Current stable release.

== Upgrade Notice ==

= 1.9.1 =
Latest stable release of Scrutiny.

== Architecture ==

```
Scrutiny/
├── Scrutiny.php              # Plugin entry point, autoloader, hooks
└── src/
    ├── Plugin.php            # Service registration & lifecycle
    ├── Admin/
    │   ├── AuditLogAdmin.php # Read-only admin UI for the audit trail
    │   └── Members/
    │       └── PersonalDataMinder.php  # Clear/Undo buttons on member edit screen
    ├── Audit/
    │   ├── GdprAuditLogger.php     # Writes log entries (no raw PII)
    │   ├── GdprAuditRepository.php # Database CRUD for the audit table
    │   ├── AuditTracker.php        # Hooks into Unity lifecycle events
    │   └── Interfaces/
    │       ├── AuditLogger.php
    │       └── AuditRepository.php
    └── Privacy/
        ├── PersonalDataObscurer.php  # Masks ACF personal data in admin/frontend
        ├── PersonalDataFields.php    # Field name constants & labels
        ├── Interfaces/
        │   └── DataObscurer.php
        └── Tsml/                     # TSML contact-field guard
            ├── Access.php            # Capability-check wrapper + Tier enum
            ├── ProtectedFields.php   # The nine contact_N_* meta keys
            ├── Masker.php            # Fixed-width placeholder renderer
            ├── FieldRenderer.php     # Admin-footer CSS/JS: lock + mask inputs
            └── SaveGuard.php         # Strips protected fields from $_POST
```

= Service graph =

```
Unity Container
    └── AuditRepository       (persistence)
    └── AuditLogger           (uses AuditRepository)
    └── AuditTracker          (uses AuditLogger — hooks into Unity lifecycle)
    └── DataObscurer          (uses AuditLogger — hooks into ACF filters)
    └── AuditLogAdmin         (uses AuditRepository + AuditLogger — admin UI)
    └── PersonalDataMinder    (admin UI — Clear/Undo on member edit screen)
    └── Tsml\Access           (capability-check wrapper)
    └── Tsml\ProtectedFields  (the nine TSML contact meta keys)
    └── Tsml\Masker           (fixed-width placeholder renderer)
    └── Tsml\FieldRenderer    (admin-only — locks/masks inputs on meeting edit)
    └── Tsml\SaveGuard        (strips protected fields from $_POST on save)
```

All services are resolved from Unity's PSR-11 container and are available after the `scrutiny_loaded` action fires.

== Requirements ==

| Requirement | Version |
|---|---|
| PHP | ≥ 8.1 |
| WordPress | ≥ 6.0 |
| Unity plugin | any |
| ACF (Advanced Custom Fields) | any |

== Developer API ==

= Accessing the container =

```php
$container = scrutiny(); // returns the shared Unity PSR-11 container
```

= Listening for plugin ready =

```php
add_action('scrutiny_loaded', function (\Psr\Container\ContainerInterface $container) {
    // Scrutiny services are available
});
```

= Logging an event manually =

```php
$logger = scrutiny()->get(\Scrutiny\Audit\Interfaces\AuditLoggerInterface::class);

// Single field
$logger->log('view', 'member', $postId, 'personal-email', 'Custom detail');

// Multiple fields at once
$logger->logBatch('delete', 'member', $postId, ['personal-email', 'mobile-number'], 'Bulk delete');
```

= Checking a user's clearance =

```php
$obscurer = scrutiny()->get(\Scrutiny\Privacy\Interfaces\DataObscurerInterface::class);

if ($obscurer->currentUserCanViewPersonalData()) {
    // show raw value
}
```

= Obscuring values programmatically =

```php
$obscurer->obscureEmail('jane.doe@example.com'); // → j•••@e•••.com
$obscurer->obscurePhone('+447911123456');         // → •••••••••456
$obscurer->obscureName('Jane Doe');              // → J••• D••
```

== Database ==

The plugin creates a single custom table on activation:

```sql
CREATE TABLE {prefix}scrutiny_audit_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    action      VARCHAR(20)  NOT NULL,
    entity_type VARCHAR(50)  NOT NULL,
    entity_id   BIGINT UNSIGNED NOT NULL,
    field_name  VARCHAR(100) NOT NULL,
    detail      VARCHAR(255) NOT NULL DEFAULT '',
    user_id     BIGINT UNSIGNED NOT NULL,
    user_login  VARCHAR(60)  NOT NULL,
    ip_address  VARCHAR(45)  NOT NULL DEFAULT '',
    logged_at   DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_entity   (entity_type, entity_id),
    KEY idx_user     (user_id),
    KEY idx_action   (action),
    KEY idx_logged_at (logged_at),
    KEY idx_field    (field_name)
);
```

The table is created via `dbDelta`, so it is safe to run `Plugin::activate()` multiple times.

== Capability ==

| Capability | Default role | Effect |
|---|---|---|
| `scrutiny_view_personal_data` | `administrator` | Sees unobscured personal data values in admin and on the frontend |
| `scrutiny_edit_personal_data` | `administrator` | May update personal data fields (email, mobile number). Without this capability, changes are silently rejected and the existing value is preserved. Fields are shown as read-only in the admin UI. |
| `scrutiny_edit_responder_certification` | `administrator` | May change a member's responder-certification stage. Without it the value stays visible but the field is read-only and any save is silently rejected. |

Grant or revoke these capabilities via any standard WordPress role-management tool.

== Personal Data Fields ==

All field name constants live in `Scrutiny\Privacy\PersonalDataFields`:

| Constant | Value |
|---|---|
| `PERSONAL_EMAIL` | `personal-email` |
| `MOBILE_NUMBER` | `mobile-number` |
| `LANDLINE_NUMBER` | `landline-number` |
| `GROUP_CONTACT_NAME` | `group-contact-name` |
| `GROUP_CONTACT_EMAIL` | `group-contact-email` |
| `GROUP_CONTACT_PHONE` | `group-contact-phone` |
| `MEETING_CONTACT_NAME` | `meeting-contact-name` |
| `MEETING_CONTACT_EMAIL` | `meeting-contact-email` |
| `MEETING_CONTACT_PHONE` | `meeting-contact-phone` |

== Testing ==

Tests use PHPUnit 10 and live in `tests/Unit/`.

```bash
composer install
./vendor/bin/phpunit
```

Test suites cover:

* `AuditLoggerTest` — log and logBatch behaviour, IP anonymisation.
* `AuditTrackerTest` / `AuditTrackerGroupTest` — lifecycle hook integration.
* `DataObscurerTest` — obscuring algorithms for email, phone, and name.
* `Privacy\Tsml\MaskerTest` — placeholder rendering for TSML contact fields.
