# Changelog

All notable changes to the Credentium® Integration plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.4.0] - 2026-12-20

### Added
- **The plugin is now translated into 22 more languages.** Bulgarian, Croatian,
  Czech, Danish, Dutch, Estonian, Finnish, French, German, Greek, Hungarian,
  Irish, Italian, Latvian, Lithuanian, Maltese, Portuguese, Romanian, Slovak,
  Slovenian, Spanish and Swedish join English and Polish. Each pack has every
  string of the English one, was reviewed by a native speaker and uses the same
  terms as the Credentium® product. Moodle picks the pack from the user's
  language, so nothing needs to be configured.

### Fixed
- The "no API credentials" message and the schedule texts now give the real
  menu paths: the plugin page is named *Credentium® Integration* (English) and
  the scheduled tasks are under *Server > Tasks > Scheduled tasks* (English and
  Polish gave a shorter path before).

## [3.3.0] - 2026-12-13

### Added
- **Second-person approval.** An organisation can require in Credentium® that
  another person approves every credential requested through the API. The plugin
  now understands that such a request waits for a decision:
  - The issuance report shows **Awaiting approval** (with the deadline),
    **Rejected** and **Expired without a decision**, with a filter and counts. A
    credential is **Issued** only once it was approved. Decisions are made in the
    Credentium® issuer panel, never in Moodle.
  - Learners are told that their credential is waiting for approval, and get the
    usual "ready to claim" notification after it was approved. If it was not
    approved, *My credentials* says "Not issued. Contact your teacher."
  - An expired request can be restored in Credentium® for 30 days. The plugin keeps
    following it, and does not let it be sent again, until Credentium® has confirmed
    after that time that it was not restored, so a learner cannot end up with two
    credentials. The cleanup of old records leaves requests alone that are waiting or
    can still be restored.
  - Completing the course again does not send a new request while an earlier one is
    waiting, rejected or restorable.
  - A rejected request can be sent again only by hand, after a confirmation.
  - **Retry** is no longer offered on an old record when the learner has a newer
    request for the same course that is under way or led to a credential.
  - Decisions reach the report even when claim status checks and reminders are
    switched off.

  For organisations without this add-on nothing changes.

### Changed
- Credentials are requested through `POST /api/credential-issue-requests`. The API
  key needs the same scopes as before.
- The hourly rate limit of a category counts requests by the time they were sent.
  A batch approved all at once therefore no longer uses up the limit.
- When Credentium® refuses a request, the report shows its reason instead of only
  the HTTP code.

- **Pausing a category holds credentials back instead of losing them.** Completions
  during a pause used to be ignored for good; they are now sent after it.
- **Switching a category off really stops its courses.** They used to fall back to
  the parent category or to the global API credentials (#1). Learners can still claim
  what they already have. In place of the "Enable" box, the category settings now offer
  three choices: the same as the parent category, on with its own settings, or off.
- **Retry** sends the template that the course uses now, so a wrong template can be
  corrected.
- When Credentium® gives no readable answer, the plugin no longer sends the request
  again by itself, because the credential may exist already. The report asks to check
  that in Credentium® before it is sent again.
- `local/credentium:manage` now opens the global settings, *Process pending* and
  *Check status now*. Before, only site administrators could use them, whatever the
  role said. No role gets this capability by default any more. Managers can open both
  reports from the administration menu.
- The "Use category API credentials" box is gone from the course settings. It had no
  effect.
- `process_single.php` was removed; the debug page of an issuance does the same.

### Fixed

Issuing:
- **One completion could lead to two credentials** when two cron processes worked on
  it at the same time. Each credential is now locked while it is being sent.
- **A credential could stay "Retrying" for ever** when the grade was not ready at the
  second attempt. Records that are already stuck are picked up again, if they are less
  than 7 days old.
- **An outdated grade could be sent** when the gradebook was waiting to be
  recalculated.
- Waiting for a grade no longer uses up the attempts meant for API errors.
- Nothing is sent any more while the plugin is switched off; the credentials wait.
- A pause, a new API key or any other change reaches running cron processes at once.
- The hourly rate limit also counts credentials from before category mode.
- An error after Credentium® had accepted a request (for example while notifying the
  learner) could send the request a second time. So could a server that went down at
  that moment.
- **Retry** works again for a credential whose background task had used up all its
  attempts, or was cut off with the server.
- A deleted course no longer makes the task fail again and again.

Claiming:
- Claim status and claim links use the credentials that the credential was requested
  with, also after the course was moved or deleted, category mode was switched on, or a
  category got credentials of its own. For older credentials the plugin finds out which
  ones those were.
- A credential that Credentium® could create only at a later attempt now reaches the
  learner. The report says when Credentium® could not create one.
- Learners get messages in their own language, and `&` in a course name is readable.

Settings and reports:
- **Switching the plugin, a category or a course off no longer erases its other
  settings**, such as the API key or the template.
- Switching a category to the global credentials keeps its own API key as long as
  learners need it to claim credentials that were requested with it.
- A mistyped API address is reported. With category mode on, it used to erase the saved
  address.
- *Refresh templates* really asks Credentium®, and no longer hides templates.
- After the API address or key was changed, the templates of the former organisation are
  no longer offered for up to an hour. Course settings name the credentials in use.
- Course settings say when the templates cannot be loaded, and keep the one in use.
  API errors are no longer printed above the page.
- A status check schedule set by hand is no longer replaced when the settings are saved.
- *Test connection* for a category shows only that category's own credentials, and
  leaves the stored templates of other categories alone.
- The report can be sorted in descending order on MySQL and MariaDB, and shows
  credentials of deleted courses.
- The credential details page (`view.php`) no longer fails on graded credentials.
- `cli/create_role.php` also grants `moodle/course:view`, without which the role could
  not open the settings. It no longer makes the role inherit a teacher's capabilities;
  run it again to correct an existing role.
- The privacy declaration lists everything that is stored, and the export names the
  right template.

### Security
- **The category and course settings pages could be made to change another category or
  course** than the one whose permissions were checked.
- A saved API key is never sent to another server: changing the address to another
  server requires entering the key again.
- The global API key is no longer sent to the address of a category that has no key of
  its own.
- The API key of a deleted category is removed as soon as no learner has a credential
  that was requested with it. Until then it is needed to claim and open them.
- Template titles, course names and API error messages are escaped on all pages.
- The build workflows use pinned, current versions of their actions.

### Upgrade notes
- Adds `approvalstate`, `approvalexpires` and `keycategoryid` to
  `local_credentium_claims`, `timesubmitted` and `keycategoryid` to
  `local_credentium_issuances`, and `inheritparent` and `useglobal` to
  `local_credentium_category_config`.
- Credentials that Credentium® had accepted, but that an error afterwards left as
  pending, retrying or failed, become *Issued*. Surplus background tasks are removed.
- Upgrade to this version **before** approval is switched on for an organisation
  that issues through Moodle. Earlier versions report a credential as issued while
  it is still waiting, and never learn that it was rejected.
- **Look at the report after the upgrade**, filtered by *Retrying*: records older than
  7 days are not sent by themselves. Use **Retry** for those that are still needed.
- **If you use category mode, check the categories whose "Enable" box is not ticked.**
  They are now really off, together with their subcategories. If courses there should go
  on issuing with the parent category's or the global credentials, choose *Same as the
  parent category* in the category settings.
- **Check who has `local/credentium:manage`** (Site administration > Users > Permissions >
  Capability overview). It had no effect before; now its holders can change the API
  address and key. Roles created from, or reset to, the Manager archetype may have it.

## [3.2.1] - 2026-11-04

### Changed
- **Moodle 5.0 is no longer supported or tested.** It reached end of life on
  5 October 2026. Supported: Moodle 4.5 LTS and 5.1–5.3. The plugin's
  `supported` range stays 4.5–5.3 (Moodle declares it as a min–max range), so it
  still installs on 5.0, but we no longer test or fix issues there. No code
  changes.

## [3.2.0] - 2026-11-04

### Added
- **Support for Moodle 5.1, 5.2 and 5.3 LTS.** The plugin is now tested in CI on
  Moodle 4.5 LTS, 5.0, 5.1, 5.2 and 5.3 (PHP 8.2–8.4). `version.php` declares
  support for 4.5–5.3; the minimum required version is unchanged (4.5).

### Fixed
- **No deprecation notice on Moodle 5.3.** The "My credentials" user-menu entry
  used `extend_user_menu::add_navitem()`, deprecated in Moodle 5.3 (MDL-88938).
  On 5.3 the plugin now uses the typed `add_menu_item()` API; 4.5–5.2 keep the
  previous call, so the entry looks and behaves the same everywhere.

### Changed
- CI matrix widened to Moodle 5.1–5.3 and PostgreSQL 17 for the 5.x jobs
  (Moodle 5.3 requires PostgreSQL 17+). User-menu tests no longer depend on the
  deprecated `get_navitems()`.

## [3.1.0] - 2026-10-15

### Added
- **Person identifier sent to Credentium** (new setting, default: none). The
  administrator can choose a Moodle user field (ID number, username or Moodle
  user id) that is sent as `personExternalId` with every issued credential.
  Credentium® treats credentials with the same identifier as one person, even
  when the user's email address changes. Empty values and values longer than
  200 characters are not sent; the privacy declaration lists the new field.

### Fixed
- **Issuance no longer fails under a dedicated adhoc task runner.** The issue
  task used `completion_info` without loading the completion library, so when
  adhoc tasks ran on their own (`admin/cli/adhoc_task.php`) every issuance
  failed with `Class "completion_info" not found` and stayed in "retrying".
  Under the regular cron it only worked when another task had loaded the
  library first.
- **The API URL field is empty on a fresh install** instead of showing "0".

## [3.0.2] - 2026-07-25

### Security
- **The API key form fields are now write-only** (global settings and category
  settings alike): the decrypted key is no longer sent back into the page HTML.
  Leaving the field blank keeps the saved key; entering a value replaces it —
  a hint under the field says so whenever a key is stored, and the key is only
  required while none is saved yet. Completes the at-rest encryption shipped
  in 3.0.1 by removing the last place the plain-text key travelled to the
  browser (the connection test still shows only the last four characters).

## [3.0.1] - 2026-07-25

### Security
- **The global API key is now encrypted at rest**, like the per-category keys
  always were. New accessors (`local_credentium_get_global_apikey()` /
  `local_credentium_set_global_apikey()`) encapsulate the encryption; every
  reader (issue client, claim client, credential resolution, test connection,
  settings page) goes through them. The upgrade re-saves an existing key in
  encrypted form; a plain-text key stored by an older version keeps working
  either way thanks to the transparent decrypt fallback.

### Changed
- Moodle Code Checker (phpcs) and PHPDoc checker are now **blocking** in CI
  (previously advisory); the whole codebase was brought into conformance.
- The separate Credentium® Claim repository has been archived; its README and
  final release point here.

### Fixed
- Local package builds no longer risk including Claude Code session data
  (`.claude/` is excluded from the ZIP and gitignored).

## [3.0.0] - 2026-07-25

### Added
- **Claim reminders built in**: the separate *Credentium® Claim* plugin
  (`local_credentiumclaim` 1.5.2) is absorbed into this plugin in its entirety.
  Issued credentials are now tracked to see whether the learner has actually
  claimed them, and learners are reminded three ways the moment one becomes
  claimable: a one-time bell/email notification, a persistent **My credentials
  (N)** entry in the user menu and profile, and a dismissible banner. "Claim"
  mints a single-use claim link through the Credentium® v2 API and opens the
  learner's Wallet; claimed credentials keep a "View in wallet" action.
- New **Claim reminders** section on the settings page: enable switch, status
  check interval (5 minutes – 4 hours; rewrites the scheduled task's cron
  expression), and banner toggle.
- New admin report **Credentium® Claim status** (status breakdown, task
  diagnostics, per-cause failure advice, "Check status now"), cross-linked
  with the issuance report via tabs.
- **Test connection** now also probes the `credentials:read` scope the claim
  feature needs, and says explicitly when the key lacks it.
- New scheduled task `sync_claim_status` (default every 15 minutes), new
  `local_credentium_claims` table, new `local/credentium:claim` capability
  (allowed for authenticated users), new `credentialready` message provider.
- Missing language strings for the API client's exception identifiers
  (`apierror`, `apinotconfigured`, `invalidjsonresponse`, `invalidresponse`,
  `issuancefailed`) in both language packs.
- GitHub Actions CI (moodle-plugin-ci: phplint, validate, savepoints,
  mustache lint and PHPUnit on Moodle 4.5/PHP 8.2 and Moodle 5.0/PHP 8.3).

### Changed
- **BREAKING / upgrade note**: sites running the separate Credentium® Claim
  plugin should upgrade this plugin first. The upgrade migrates all claim
  tracking rows (preserving claim status, banner dismissals and check
  timestamps — nobody is re-notified) and the Claim plugin's settings, then
  disables the legacy plugin. **Uninstall `local_credentiumclaim` afterwards**;
  the settings page and claim report keep reminding you until it is gone.
- A customised claim status-check interval is *not* carried over from the
  legacy plugin: the new task starts at the 15-minute default — re-select the
  interval in the settings if you had changed it.
- Minimum required Moodle version is now 4.5 (`2024100700`): the banner and
  user-menu surfaces use the Hooks API. The plugin already only supported
  4.5–5.0, so no supported site is affected.
- The build package now excludes internal development documents (`docs/`).

## [2.0.7] - 2026-07-24

### Fixed
- **Missing message provider label**: the notification preferences page rendered a raw
  `[[messageprovider:credentialissuance]]` placeholder instead of a label. Added
  `messageprovider:credentialissuance` to both the English and Polish language packs.
- **Uninformative notification subject**: every credential notification was titled
  "Credentium® Integration" (the plugin name), forcing students to open it to learn what
  happened. The subject now describes the event — "You've earned a digital credential" /
  "Masz nowe cyfrowe poświadczenie" — with a separate subject for the failure case.
- **Misleading success message**: the notification claimed the credential "has been issued
  successfully", when in fact the plugin had only *requested* issuance from Credentium.
  Students went looking for a credential that did not exist yet. The message now states that
  issuance has been requested, that it normally completes within 15 minutes, and that a
  separate notification follows when the credential is ready to claim.
- **Misleading failure message**: the failure notification promised "We will retry
  automatically", but it is only sent from `mark_failed()` — after all three retries are
  already exhausted. It now directs the student to their teacher or the site administrator.
- **Incomplete Polish language pack**: `pluginversion`, `pluginversion_info`,
  `categoryenabled` and `categoryenabled_help` had no Polish translation and silently fell
  back to English.

### Changed
- **Polish terminology unified**: "certyfikat" replaced with the product term "poświadczenie"
  across the Polish language pack (61 occurrences, with grammatical gender corrected from
  masculine to neuter). "Mikropoświadczenie" is retained where the English source says
  "microcredential".
- Notification bodies are now multi-paragraph; `send_notification()` renders the HTML variant
  with `nl2br()` and formats the course name with `format_string()` (escaped for the HTML
  part, unescaped for the plain-text part).
- Notifications now set `smallmessage`, which Moodle uses for the mobile app and digests.

### Added
- `tests/lang_test.php`: regression tests guarding language-pack completeness — English/Polish
  key parity, detection of untranslated (copy-pasted) values, `{$a}` placeholder parity, and
  the presence of labels for every message provider, capability and scheduled task.

## [2.0.6] - 2026-02-09

### Fixed
- **Critical MariaDB/MySQL SQL compatibility**: Fixed `IS NOT DISTINCT FROM NULL` syntax error
  that occurred when connecting to Credentium from the plugin configuration page. MariaDB and MySQL
  do not support the `IS NOT DISTINCT FROM` SQL syntax which Moodle DML generates automatically
  when `null` values are passed in condition arrays to methods like `delete_records()` and
  `get_records()`. Replaced all DML calls that could receive null `categoryid` with explicit
  SQL using `IS NULL` / `= :param` conditional logic.

### Technical Details
- Fixed `cache_templates()` in `classes/api/client.php`: `delete_records()` with null categoryid
  now uses `delete_records_select()` with explicit `IS NULL` clause
- Fixed `get_cached_templates()` in `classes/api/client.php`: `get_records()` with null categoryid
  now uses `get_records_select()` with explicit `IS NULL` clause
- The `get_cached_templates()` cache-time check was already fixed in a previous version using
  `get_field_sql()` with explicit SQL, but the subsequent `get_records()` and `delete_records()`
  calls in the same class were still using condition arrays vulnerable to the same issue
- All fixes are compatible with MariaDB, MySQL, and PostgreSQL

## [2.0.5] - 2026-01-28

### Fixed
- **Critical language strings bug**: Fixed missing English language strings that caused `[[globalsettings]]`,
  `[[dataretention]]` and `TODO: missing help string [apiurl_global_help]` errors on the settings page.
  The English language file was out of sync with the Polish translation and the admin_settings.php UI.
- **Missing admin_settings.php**: Restored the admin settings page file that was accidentally excluded from the repository.
- **settings.php mismatch**: Fixed settings.php to properly redirect to admin_settings.php for consistent UI.

### Technical Details
- Added 30+ missing English language strings to match Polish translations
- Strings added: `globalsettings`, `apiurl_global_help`, `apikey_global_help`, `dataretention`,
  `dataretention_help`, `categorymode_info_heading`, `categorymode_info_text`, `testconnection_disabled`,
  and many more testconnection_*, privacy:metadata:credentium_api:*, category settings strings

## [2.0.4] - 2026-01-27

### Fixed
- **Raw grade handling**: Credentials now send raw grade points to API instead of percentage.
  The API expects raw values and handles conversion internally.
- **Multi-assessment template restriction**: Templates with multiple Learning Assessments are now
  marked as unsupported and cannot be selected for courses. Only templates with 0 or 1 Learning Assessment are allowed.

### Added
- Plugin version display in global settings header for easier troubleshooting.

## [2.0.3] - 2026-01-21

### Fixed
- **Grade race condition**: Fixed issue where credentials were issued with stale grades.
  When a user improved their grade (e.g., from 15% to 80%), credentials could be issued
  with the old grade due to a race condition between course completion events and grade
  aggregation. The plugin now waits for grade aggregation to complete before issuing.

### Changed
- Grade is no longer fetched at course completion event time
- Added freshness check with 60s tolerance and gradebook needsupdate signal
- Implemented conditional regrade (only on first attempt or when course needs it)
- Changed retry mechanism to use `reschedule_or_queue_adhoc_task()` to prevent duplicate tasks
- Added locking in observer to prevent race condition duplicate issuances
- Added `timecompleted` column to track completion-event time

### Technical Details
- Max retry attempts: 5 (~44 minutes total wait)
- Backoff delays: 15s -> 60s -> 180s -> 600s -> 1800s
- Freshness tolerance: 60 seconds
- Gradebook settled (no needsupdate) accepted after first retry
- Grade stored as raw points; converted to percentage when sending to API

## [2.0.2] - 2026-01-20

### Fixed
- **API Key Authentication**: Fixed critical bug where dots (`.`) were being stripped from API keys during sanitization. Credentium API keys use the format `cred_xxxxx.yyyyy` where the dot separates the public ID from the secret. Changed `PARAM_ALPHANUMEXT` to `PARAM_RAW_TRIMMED` to preserve all characters in the API key.

## [2.1.1] - 2025-01-18

### Added
- **External service privacy declaration**: Privacy API now properly declares data sharing with Credentium® (paid third-party service)
- **Expanded PHPUnit tests**: Added lib_test.php and observer_test.php for improved test coverage
- **External services documentation**: README now clearly documents data transmission to Credentium® API
- **Paid service notice**: README prominently states Credentium® is a PAID SaaS service (plugin is free, service is paid)
- **Supported Moodle versions declaration**: Added explicit Moodle 4.5-5.0 support to version.php

### Changed
- **Privacy metadata**: Updated all privacy language strings to clarify external API data sharing
- **README.md**: Updated version to 2.1.1 and added comprehensive privacy/external services section

### Moodle Plugin Directory Compliance
- Addressed critical gaps from Moodle plugin contribution checklist
- External service communication now properly documented
- Privacy implications clearly stated for GDPR compliance
- Ready for Moodle plugin directory submission (pending screenshots)

## [2.1.0] - 2025-01-18

### Added
- LICENSE file with GPLv3 license
- CHANGELOG.md for version history tracking
- thirdpartylibs.xml declaration
- Plugin icon (pix/icon.svg)
- Screenshots folder for Moodle plugin directory
- Basic PHPUnit test skeleton for privacy provider
- Developer documentation (DEVELOPMENT.md)

### Changed
- Improved developer documentation structure

### Removed
- Deprecated `$plugin->cron` line from version.php (deprecated in Moodle 4.5+)

### Plugin Directory
- Plugin is now ready for submission to the official Moodle plugin directory

## [2.0.6] - 2024-11-18

### Fixed
- Removed duplicate "Credentium Settings" heading on global settings page
- Added missing help tooltips for categorymode and debuglog settings

## [2.0.5] - 2024-11-18

### Added
- Custom admin settings page (admin_settings.php) with Moodle form for consistent UI
- Help tooltips for all settings fields

### Changed
- Global settings page now uses same visual style as category settings page
- Converted settings.php to use admin_externalpage for better UI consistency

## [2.0.4] - 2024-11-18

### Added
- Client-side validation for Test Connection button in both global and category settings
- JavaScript validation prevents testing with empty API URL or API Key fields

### Changed
- Test Connection button now validates fields before opening test page

## [2.0.3] - 2024-11-18

### Added
- Help tooltips for API URL and API Key fields in category settings form

### Fixed
- SECURITY: Test Connection now uses category-specific credentials instead of global credentials
- Test Connection page now properly handles categoryid parameter
- Capability checks based on context (category vs global)
- Back link returns to correct settings page based on context

## [2.0.2] - 2024-11-18

### Fixed
- Fixed navigation callback function name from `local_credentium_extend_navigation_category()` to `local_credentium_extend_navigation_category_settings()`
- Category settings link now appears in category navigation menu when category mode is enabled

## [2.0.1] - 2024-11-18

### Fixed
- Removed duplicate title on Test Connection page
- Fixed MariaDB/MySQL compatibility by replacing PostgreSQL-specific `IS NOT DISTINCT FROM` with conditional NULL-safe comparisons
- Fixed SQL syntax errors in client.php and issue_credential.php

## [2.0.0] - 2024-11-06

### Added - Multi-Tenant Support
- **Per-category API configuration**: Each course category can have its own API URL and API key
- **Category tree inheritance**: Courses automatically inherit credentials from parent categories (up to 10 levels)
- **Course-level override option**: Courses can optionally use category or global credentials
- **Template cache isolation**: Each category maintains its own template cache to prevent cross-tenant data leakage
- **Rate limiting per category**: Configurable hourly rate limits to prevent API abuse
- **Operational controls**: Pause credential issuance per category without affecting others
- **Feature flag**: Category mode can be enabled/disabled globally for gradual rollout
- **API key encryption**: Category and global API keys are encrypted at rest using Moodle's encryption API

### Added - New Database Tables
- `local_credentium_category_config`: Stores category-level configuration (apiurl, apikey, paused, ratelimit)
- Added `categoryid` field to `local_credentium_issuances` for rate limiting tracking
- Added `inherit_category` field to `local_credentium_course_config` (default=1)
- Modified `local_credentium_templates_cache` with composite unique index (templateid, categoryid)

### Added - Configuration Resolution
- `local_credentium_resolve_course_config()`: Merges course settings with category credentials
- `local_credentium_resolve_category_config()`: Walks category tree to find nearest enabled configuration
- Static caching prevents repeated database queries within the same request

### Added - New UI Pages
- `category_settings.php`: Category-level configuration interface with proper form validation
- Navigation link appears in category settings when category mode is enabled

### Added - Encryption Support
- `local_credentium_encrypt_apikey()`: Encrypts API keys using Moodle's encryption API
- `local_credentium_decrypt_apikey()`: Decrypts API keys with fallback to plain text for migration
- `local_credentium_save_category_config()`: Handles encryption automatically
- `local_credentium_get_category_config()`: Handles decryption automatically

### Changed
- API client now accepts optional categoryid parameter for cache isolation
- Template cache queries use categoryid for multi-tenant isolation
- Rate limit checking now uses categoryid to track per-category limits
- Test connection page supports both global and category contexts

### Database Migration
- Upgrade script (version 2025080100) handles migration from v1.1.8
- Clears template cache to force rebuild with new schema
- Backward compatibility maintained - category mode disabled by default

### Security
- API keys encrypted at rest with automatic encryption/decryption
- Cross-database compatibility (MariaDB, PostgreSQL, MySQL)
- Proper capability checks for category management

## [1.1.8] - 2024-10-XX

### Added
- Initial stable release
- Course completion event observer
- Automatic credential issuance upon course completion
- Template caching (1-hour TTL)
- Grade inclusion support with retry logic
- Adhoc task for asynchronous processing
- Privacy API implementation (GDPR compliance)
- Admin report interface
- Course-level configuration
- Test connection functionality
- Debug logging option

### Features
- Event-driven credential issuance
- Retry logic with exponential backoff for grade aggregation
- Comprehensive error handling and logging
- Security: encrypted API keys, parameterized queries, capability checks
- Multi-language support (English)

---

**Developed by CloudTeam Sp. z o.o.**

For more information, visit: https://github.com/cloudteam-pl/moodle-local_credentium
