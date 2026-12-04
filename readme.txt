=== ShinseiFlow – Application Review & Approval Workflow ===
Contributors: tungchi07
Tags: application form, approval workflow, review, notifications, form management
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.4.3.72
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create application forms and manage reviews, approvals, email verification, applicant updates, secure attachments, and multilingual workflows.

== Description ==

= More Than an Application Form — A Complete Review and Approval Workflow =

ShinseiFlow is a free, open-source WordPress plugin for managing application reviews and approvals.

Beyond creating forms and collecting submissions, ShinseiFlow focuses on what happens after an application is submitted: submission intake, manual review, approval or rejection, requests for additional information, resubmission, and result notifications.

Administrators can manage application details, review statuses, and follow-up tasks directly in WordPress. Applicants do not need WordPress accounts: after email verification, they can check their status, view submitted information, and make revisions or resubmit when permitted.

Application records and review workflows are managed on your WordPress site without a separate application-management SaaS platform.

= Use Cases =

* Government and public services: administrative applications, grants, permits, and public calls.
* Schools and educational institutions: scholarships, research projects, and event applications.
* Businesses and organizations: internal requests, eligibility reviews, and approvals.
* Nonprofits: volunteer recruitment, project applications, and resource allocation.
* Arts and creative industries: open calls, competitions, and exhibition applications.
* Download eligibility reviews: distribution of designated files after approval.

= Key Features =

* Customizable application forms: field types, required fields, consent items, sections, multi-step flows, name/email/phone system fields, and application number rules.
* Application review and approvals: review submissions and attachments, approve or reject, request revisions, track application histories and status changes, and manage role-based access.
* Applicant lookup, revisions, and resubmission: applicants verify their registered email and application number to access permitted information and actions without creating WordPress accounts.
* Email notifications: configurable submission and review notifications, with applicant email verification. Reliable WordPress mail delivery and scheduling are required.
* Encrypted attachments: new uploads are encrypted and checked for authorization before access, with image/Lightbox and PDF previews, and encryption key backup and restoration.
* Multilingual form content: field labels, options, consent items, and frontend messages can be configured in multiple languages.
* Optional AI-assisted translation: OpenAI or Google Gemini may translate administrator-configured text when initiated by an administrator; applicant submissions are not automatically sent to AI providers.
* Anti-spam and access protections: rate limits, verification-email resend limits, duplicate-submission prevention, and authorization checks. Optional Cloudflare Turnstile requires a Cloudflare account and manual setup (see External Services).

Existing attachments from earlier releases retain their original storage formats and are not automatically re-encrypted. The plugin attempts to block direct HTTP access to its dedicated attachment directory, but administrators must verify protection on their actual hosting environment. See Attachment Storage and Recovery for server-specific limitations.

= System Requirements =

* WordPress 6.5 or later.
* PHP 8.0 or later.
* Applicant email verification requires HTTPS, working mail delivery, and WordPress scheduling.
* Attachment operations require native PHP Sodium encryption support and appropriate filesystem permissions.

When attachment encryption is unavailable, new attachments are not stored using an unencrypted fallback.


== Installation ==

1. Search for ShinseiFlow in the WordPress plugin installer, or upload the plugin package.
2. Install and activate ShinseiFlow – Application Review & Approval Workflow.
3. Configure application forms, review workflows, and notification emails.
4. Configure languages, attachments, security, and privacy settings as needed.
5. Create frontend pages and place the relevant shortcodes.
6. Submit a test application to verify form submission, mail delivery, and application lookup.

= Shortcodes =

* `[tcarm_form]` — Application form.
* `[tcarm_status]` — Application status lookup.
* `[tcarm_view]` — Authorized application details.
* `[tcarm_edit]` — Application revision and resubmission.


== Frequently Asked Questions ==

= How is ShinseiFlow different from a regular form plugin? =

Regular form plugins mainly collect submissions. ShinseiFlow also manages manual reviews, approvals and rejections, requests for additional information, resubmissions, notifications, and application history.

= Do applicants need WordPress accounts? =

No. Applicants start a lookup with their application number and registered email address, then verify their identity before accessing their own application.

= Can applicants revise or resubmit information? =

Yes, when the current application status and permissions allow it, after completing email verification.

= Does it support multilingual forms? =

Yes. Labels, descriptions, choices, consent items, and frontend messages can be configured in multiple languages. WordPress standard localization is also supported.

= Are AI translation and Cloudflare Turnstile required? =

No. Both are optional and require administrator configuration of third-party services.

= Are all attachments encrypted? =

New application attachments are encrypted. Historical attachments retain their original format; upgrades do not automatically re-encrypt them. Administrators should verify the dedicated directory's HTTP access protection.

= Does Nginx require additional configuration? =

It may. Standalone Nginx ignores `.htaccess`; configure equivalent HTTP access restrictions for the dedicated attachment directory, especially when older plaintext attachments exist.

= What happens if an encryption key is lost? =

The corresponding key is required for decryption. If the only usable key is lost, affected encrypted attachments cannot be recovered. Back up the database, uploads, and keys separately.

= Is ShinseiFlow free? =

Yes. It is free and open source under GPL-2.0-or-later.


== External Services ==

This plugin can connect to external services only when related features are enabled or used by an administrator.

= Cloudflare Turnstile =

Cloudflare Turnstile is disabled by default. This plugin loads the Cloudflare Turnstile JavaScript API only when a site administrator explicitly enables Turnstile in the plugin settings and configures the required site key and secret key.

When enabled, Turnstile is used to verify whether a form submission is made by a human and to help protect application forms from automated spam submissions.

A Cloudflare account and a Turnstile widget configured for this website are required. Create the widget in your Cloudflare dashboard to obtain its Site Key and Secret Key. In ShinseiFlow's Security Settings, enter both keys, select the forms to protect, enable Turnstile, and save the settings.

The Site Key is a public identifier used by the frontend widget. The Secret Key is used by this site's server to verify tokens with Cloudflare and is not included in the frontend widget.

When Turnstile is enabled and configured, this plugin loads the Turnstile JavaScript API from:

https://challenges.cloudflare.com/turnstile/v0/api.js

When a protected form is submitted, this plugin sends the Turnstile response token to Cloudflare for server-side verification using:

https://challenges.cloudflare.com/turnstile/v0/siteverify

When a protected form displays the widget, the visitor's browser connects to Cloudflare, which processes IP addresses and browser signals as described in its Turnstile privacy notice. During server-side verification, ShinseiFlow includes the response token, Secret Key, and server-detected client IP address in the Siteverify request body. Application field values and uploaded files are not included in this Siteverify request.

If Turnstile is disabled or not fully configured, this plugin does not load the Turnstile script and does not send Turnstile verification requests.

Cloudflare Turnstile is provided by Cloudflare, Inc.

Setup documentation:
https://developers.cloudflare.com/turnstile/get-started/

Service terms (Self-Serve Subscription Agreement):
https://www.cloudflare.com/terms/

Turnstile privacy notice:
https://www.cloudflare.com/turnstile-privacy-policy/

Privacy Policy:
https://www.cloudflare.com/privacypolicy/

= OpenAI API =

This plugin can connect to the OpenAI API when an administrator manually uses the AI translation feature.

The AI translation feature may send form labels, descriptions, placeholders, and other translation target text configured in the plugin to OpenAI for translation.

The plugin does not automatically send application submissions to OpenAI as part of the normal application workflow.

OpenAI API is provided by OpenAI, L.L.C.

Terms of Use:
https://openai.com/policies/terms-of-use/

Privacy Policy:
https://openai.com/policies/privacy-policy/

= Google Gemini API =

This plugin can connect to the Google Gemini API when an administrator manually uses the AI translation feature and selects Gemini as the AI provider.

The AI translation feature may send form labels, descriptions, placeholders, and other translation target text configured in the plugin to Google for translation.

The plugin does not automatically send application submissions to Google Gemini as part of the normal application workflow.

Google Gemini API is provided by Google LLC.

Terms of Service:
https://policies.google.com/terms

Privacy Policy:
https://policies.google.com/privacy

== Attachment Storage and Recovery ==

New applicant and administrator application attachments use Native PHP Sodium
secretstream encryption in the standard WordPress uploads directory. PHP 8.0+
must provide the native secretstream functions in the web/FPM environment.
Without them, new attachments fail closed; forms without attachments continue
to work. There is no plaintext fallback and no external encryption service.

Attachment previews and PDF GET/HEAD/single-range reads use a permission-checked
endpoint. Each read verifies the complete encrypted file before sending content;
large or repeated PDF ranges therefore have a CPU cost that varies by host.
No public decrypted thumbnails or disk plaintext cache are created.

A separate random per-site key and key identity are stored in non-autoload
options, independently of WordPress salts. Back up the database, uploads and key
before moving a site. Privacy settings provides HTTPS-only key
backup/recovery for manage_options administrators. Store key backups privately
and separately; losing the sole key makes ciphertext unrecoverable.
Recovery with orphan-only ciphertext requires restoring trusted database
attachment records before importing the key. This is
server-side storage protection, not end-to-end encryption or protection against
an attacker who controls the database and key. Backups must be protected too.

Existing applications and attachments keep their original storage format when
upgrading. There is no built-in manual or automatic legacy encryption migration.
New applications and new or replacement attachments on existing applications use
the encrypted upload path. Legacy metadata, version 1 records, version 2 records
and existing legacy-to-encrypted mappings retain permission-checked reads.
Older plaintext files may remain accessible through previously known public URLs
depending on the web server and caches; authorized previews do not revoke them.
Do not assume that all historical attachments are encrypted.

From version 0.4.3.70, ShinseiFlow installs a directory-scoped HTTP denial rule in
the dedicated tcarm-applications directory located through wp_upload_dir(). This
also runs on the first WordPress request after an update, independently of the
database version and without reactivation. Direct static-file requests do not
initialize WordPress: visit a WordPress page after updating before testing access.
Attachments are not moved, re-encrypted or deleted. Authorized PHP endpoints
continue to read legacy and encrypted files locally. Media-library files and
shared approval downloads outside this dedicated directory are not changed.

Only the ShinseiFlow Attachment HTTP Protection marker block is managed. Custom
rules outside it are retained; incomplete markers, unsafe paths, conflicting rules
or filesystem failures stop automatic modification and require administrator review.
Concurrent plugin writers are locked and observed external changes abort the
update. Editors that ignore advisory locks cannot be made transactional by PHP;
avoid editing this file while the update runs. Initialization does not recursively
scan historical files or child configuration files.

Configured rules are not proof of HTTP protection. The management screen keeps
HTTP verification pending; it does not provide a checkbox that certifies safety.
An administrator must test anonymous GET, HEAD and Range requests for harmless
test files in the actual historical subdirectories and verify HTTP 403, not 500,
while authorized previews and PDF reads still work. Child authorization overrides,
alternate public URLs, aliases, object storage and CDN caches require separate review.

Apache 2.4 and compatible LiteSpeed configurations must permit the relevant
.htaccess authorization directives. Standalone Nginx ignores .htaccess and needs
a hosting-provider rule for the actual dedicated attachment URL prefix; fronting
proxies must not serve these files without applying equivalent restrictions.
Filesystem failures or an unsupported server do not remove existing plaintext
exposure. Previously cached or downloaded copies cannot be revoked by an origin
rule; review and purge CDN caches separately. No automatic external HTTP probe is
performed. Never treat a successful rule-file write as a passed HTTP test.

Partially completed historical conversions retain their ciphertext, ownership,
mappings, intent and cleanup records. Cleanup does not start new conversions or
repair mappings. When completion cannot be verified, files and recovery indexes
are retained for review rather than deleted. Shared media and unindexed historical
files are not deleted based only on their location or filename.

Soft deletion preserves ciphertext for restoration but denies applicant access.
Permanent deletion and replacement use trusted cleanup manifests. Deactivation
retains files, records and keys. Uninstall retains them when data retention is
selected; when deletion is selected it cleans owned files before removing records
and the key. If cleanup fails or its bounded runtime is exceeded, recovery data
and the key remain for retry after reinstall. Never remove the only recovery data
manually. Shared media-library and approval-download files are not auto-deleted.

Local writable uploads and working filesystem locks are required for attachment
operations. Validate backup/recovery, PDF previews and legacy compatibility on your actual
web server, database and storage before deployment. New encrypted storage does not
require Apache/Nginx changes; blocking direct HTTP access to older plaintext files
requires compatible directory rules or equivalent host configuration as described
above. Sodium compatibility libraries are not bundled.

== Changelog ==

= 0.4.3.72 =
* Added generic applicant email lookup feedback for public rate limits while preserving neutral application responses.

= 0.4.3.71 =
* Made submission and applicant-access rate limits atomic, with fail-closed database handling and preservation of active legacy limits.

= 0.4.3.70 =
* Added scoped HTTP direct-access protection for application attachments, safe configuration updates and explicit host-verification diagnostics.

= 0.4.3.69 =
* Clarified Cloudflare Turnstile setup requirements and third-party service data disclosures.

= 0.4.3.68 =
* Validated fixed-format applicant session and return cookies while preserving email verification, authorization checks, and download return behavior.

= 0.4.3.67 =
* Validated fixed-format browser cookies without changing credential contents, cookie settings, or attachment ownership checks.

= 0.4.3.66 =
* Validated fixed-format retry and attachment request values without changing credential contents or authorization checks.

= 0.4.3.65 =
* Prepared failed-submission consent and verified pending attachments in the nonce-validated handler while preserving secure form recovery.

= 0.4.3.64 =
* Passed validated submission language explicitly to redirect helpers while preserving their existing fallbacks.

= 0.4.3.63 =
* Clarified strict request-method checks without changing accepted methods.
* Reused verified lookup data for email-verification resend fields.
* Scoped attachment security notices to registered admin screens.

= 0.4.3.62 =
* Stopped uninstall cleanup when database inventories cannot be verified, preserving recovery data.
* Verified applicant access revocation before access-changing operations.
* Safely handled missing or invalid request methods in frontend form recovery.

= 0.4.3.61 =
* Simplified bounded PDF signature reads and encryption-key backup JSON output while preserving attachment protection.

= 0.4.3.60 =
* Added AI translation for dropdown, radio, and checkbox group choice labels using the existing translation action.
* Preserved manual translations and choice identities during asynchronous translation, and rejected oversized or incomplete translation batches.

= 0.4.3.59 =
* Added multilingual choice labels for dropdown, radio, and checkbox group fields.
* Preserved shared choice values, historical application data, and translations for disabled languages.

= 0.4.3.58 =
* Prevented attachment cleanup when database references cannot be verified.
* Added browser-bound submission receipts to prevent duplicate applications.
* Added safe continuation of interrupted attachment commits without repeating completion notifications.

= 0.4.3.57 =
* Prevented failed application inserts from being reported as successful submissions.
* Restored failed submission input securely using short-lived, browser-bound, single-use form recovery.

= 0.4.3.56 =

* Enabled shared image Lightbox assets for frontend application attachment previews.
* Added keyboard focus handling, localized controls and image loading feedback.
* Preserved existing attachment URLs, authorization and encrypted storage behavior.

= 0.4.3.55 =

* Simplified the attachment protection status and key backup interface.
* Kept recovery and cleanup actions in Advanced Management without changing attachment security behavior.

= 0.4.3.54 =

* Removed active legacy attachment encryption migration and its admin controls.
* Preserved legacy, encrypted and partially converted attachment compatibility.
* Retained recovery records and blocked cleanup when historical conversion completion cannot be verified.

= 0.4.3.53 =

* Simplified the Attachment Security overview with environment, key and migration status.
* Grouped attachment maintenance actions and warnings in a collapsible Advanced Management section.
* Moved privacy settings saving to the bottom of the page while keeping maintenance forms separate.

= 0.4.3.52 =

* Removed duplicate translation fields and exposed all 88 built-in translation keys.
* Preserved existing translations and multiline verification email content when saving.
* Localized attachment maintenance status labels and refreshed the gettext template.

= 0.4.3.51 =

* Encrypted application attachments with Native Sodium secretstream and permission-checked reads.
* Added key backup/recovery, resumable legacy migration and recoverable attachment cleanup.
* Preserved upload ownership, applicant verification sessions and the existing database schema.

= 0.4.3.50 =

* Validated attachment provenance with server-owned upload records and single-use, browser-bound references.
* Revalidated legacy attachment previews with safe filename-only fallback for unverifiable files.
* Corrected email verification icons using the bundled Material Symbols font.

= 0.4.3.49 =

* Replaced application-number and email lookup authorization with single-use email verification and one-hour applicant sessions.
* Required verified applicant sessions for approved downloads and disabled legacy token authorization.
* Added verification rate limits, resend cooldowns, and access invalidation after email changes or deletion.
* Applicant verification requires HTTPS, working WordPress scheduled tasks, and email delivery.

= 0.4.3.48 =

* Updated WordPress compatibility information for WordPress 7.1.

= 0.4.3.47 =

* Removed misleading “Back to top” buttons from frontend workflow screens where more relevant navigation actions are already available.

= 0.4.3.46 =

* Updated System Field base labels to Japanese and refreshed the translation template.

= 0.4.3.45 =

* Added protected system fields for applicant name, contact email, and contact phone so core application data is stored consistently.

= 0.4.3.44 =

* Fixed repeated Cloudflare Turnstile verification during application status lookups.

= 0.4.3.43 =

* Fixed Turnstile submission hashing for multi-value application fields such as checkbox groups.

= 0.4.3.42 =

* Bundled Material Symbols locally for reliable frontend step icons without external font dependencies.

= 0.4.3.41 =

* Applied final context-specific late escaping improvements for WordPress.org review compliance.

= 0.4.3.40 =

* Refactored download file settings rendering for WordPress.org output escaping compliance.

= 0.4.3.39 =

* Refactored application number settings rendering for WordPress.org output escaping compliance.

= 0.4.3.38 =

* Refactored application detail admin renderers for WordPress.org output escaping compliance.

= 0.4.3.37 =

* Refactored additional admin settings renderers for WordPress.org output escaping compliance.

= 0.4.3.36 =

* Refactored additional admin renderers for WordPress.org output escaping compliance.

= 0.4.3.35 =

* Refactored admin confirmation modal rendering for WordPress.org output escaping compliance.

= 0.4.3.34 =

* Updated the WordPress.org contributor username.

= 0.4.3.33 =

* Hardened inline-script JSON encoding to prevent script-breakout risks while preserving existing admin behavior.

= 0.4.3.32 =

* Improved recipient, CC, and BCC email sanitization while preserving multi-address support.

= 0.4.3.31 =

* Moved application detail admin inline CSS to the enqueued admin stylesheet for WordPress.org compliance.

= 0.4.3.30 =

* Removed the built-in arbitrary Custom CSS settings for WordPress.org compliance.

= 0.4.3.29 =

* Unified About-page resource and support card structure.
* Replaced resource external-link icon with a clear action button.
* Refined About-page card height and spacing.

= 0.4.3.28 =

* Unified About-page resource and support card heights.
* Refined card spacing and vertical rhythm.

= 0.4.3.27 =

* Simplified About-page resource links.
* Updated project support URL.
* Refined resource card spacing.

= 0.4.3.26 =

* Added multilingual Consent item fields.
* Added AI translation support for Consent content.
* Added language-aware Consent rendering with base-language fallback.
* Preserved existing Consent behavior and data compatibility.

== Documentation and Support ==

Project website: https://labs.tungchi.jp/shinseiflow/

GitHub: https://github.com/tungchi0707/shinseiflow-application-review

WordPress.org: https://wordpress.org/plugins/shinseiflow-application-review/

ShinseiFlow is independently developed and maintained, and remains free under GPL-2.0-or-later. Optional project support: https://labs.tungchi.jp/support-the-project/
