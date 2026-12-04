# ShinseiFlow

**Application Review & Approval Workflow for WordPress**

[English](README.md) | [日本語](README_ja.md) | [繁體中文](README_zh-Hant.md)

## Overview

ShinseiFlow is an open-source WordPress plugin for receiving applications, reviewing submissions, managing approval decisions, sending notifications, and providing approved downloads within your own WordPress site.

It is designed for organizations that need more than a simple contact form. ShinseiFlow supports the application lifecycle, from submission and review to approval, rejection, permitted revisions, resubmission, and applicant follow-up.

Applicants do not need WordPress accounts. One-time email verification links and short-lived applicant sessions protect access to application details, revisions, and approved downloads.

## Who is ShinseiFlow for?

ShinseiFlow is suitable for organizations and teams that want to manage structured application workflows directly in WordPress without relying on an external SaaS platform.

## Typical Use Cases

- Local government applications
- Grant and subsidy applications
- Scholarship applications
- Event registrations
- Volunteer recruitment
- Contest entries and open calls
- Usage permission applications
- Internal approval requests
- Download eligibility reviews
- Any application process that requires human review

## Not Just a Form Builder

Traditional form plugins focus mainly on collecting submissions.

ShinseiFlow focuses on what happens after submission:

- Review applications in the WordPress admin
- Approve or reject applications
- Communicate review feedback and rejection reasons
- Send workflow-based notification emails
- Let applicants check their current status and submitted content
- Allow revisions and resubmissions
- Provide downloadable files after approval
- Preserve application history and status changes

## Key Features

- Customizable application forms
- Built-in applicant name, email, and phone system fields
- Multiple custom field types
- Consent fields
- Section-based form organization
- Multi-step application flow
- Application review and approval workflow
- Approval and rejection management
- Role-based access to application management
- Applicant email verification without WordPress accounts
- Authorized status lookup and submitted-content viewing
- Revision and resubmission of rejected applications
- Email notification templates
- Authorized file downloads after approval
- Automatic encryption of new application attachments
- Authorized image Lightbox and PDF previews
- Encryption key backup and recovery
- Optional Cloudflare Turnstile support
- Anti-spam, atomic rate limits, and verification-email resend limits
- Duplicate-submission prevention and secure failed-submission recovery
- Multilingual field labels, choice labels, Consent items, frontend labels, and messages
- AI-assisted translation for configurable form content
- Frontend display settings
- Privacy and data retention settings
- Application history and audit timeline

## Requirements

- WordPress 6.5 or later
- Tested up to WordPress 7.1
- PHP 8.0 or later
- HTTPS, working WordPress mail delivery, and scheduled tasks for applicant email verification
- Native PHP Sodium secretstream support in the web/FPM environment for attachment operations
- Writable local uploads storage and working filesystem locks for attachments
- License: GPL-2.0-or-later

If attachment encryption is unavailable, new uploads fail closed: they are not saved as plaintext. Forms that do not require attachments can still be submitted.

## Installation

1. Upload the plugin folder to `/wp-content/plugins/`, or install it through the WordPress admin.
2. Activate **ShinseiFlow – Application Review & Approval Workflow**.
3. Configure the application form, email templates, security settings, languages, and frontend pages.
4. Add the required shortcodes to your WordPress pages.
5. Submit a test application over HTTPS and verify email delivery, status lookup, and permitted resubmission.
6. Verify attachment previews, back up the encryption key, and test historical attachment HTTP protection on the actual host.

## Shortcodes

- `[tcarm_form]` — Application form
- `[tcarm_status]` — Email verification entry and authorized application status
- `[tcarm_view]` — Authorized application details and attachment previews
- `[tcarm_edit]` — Authorized revision and resubmission of rejected applications

## Applicant Verification and Follow-up

1. The applicant fills in the form, reviews the content, and submits the application.
2. To look it up, they enter the application number and registered email address. These details alone do not grant access. The response is neutral: it does not confirm that a record exists or that email was delivered.
3. When the details match and security checks allow it, the site schedules a one-time verification email. The link expires after 15 minutes. Opening the link displays a confirmation page; access is granted only after confirmation.
4. Successful verification creates a one-hour applicant session in that browser. Within it, the applicant can check status, view permitted content and attachments, and download available files after approval. Rejected applications can be revised and resubmitted; resubmission returns them to pending review.

Refreshing a page does not extend the session indefinitely. After expiry, verification is required again; each browser or device needs its own verified session. Allow at least 60 seconds before requesting another verification email. Other rate limits may also apply, and mail delivery depends on the site's mail and scheduling setup.

The current review interface offers approve/reject actions. Historical “Additional Information Requested” (`needs_more`) records remain readable for compatibility; they do not provide a new request-creation workflow.

## Attachment Protection and Recovery

### New Uploads and Authorized Previews

New applicant and administrator application attachments are automatically encrypted with native PHP Sodium secretstream in the standard WordPress uploads directory. This also applies to new or replacement uploads on existing applications. No separate encryption switch or external encryption service is required, and there is no plaintext fallback.

Application attachment links use a permission-checked endpoint. Administrators need the appropriate WordPress capability; applicants need a valid session for the application. Pending previews are bound to their upload browser and form flow. Knowing a filename or upload reference does not grant access.

Image thumbnails, Lightbox previews, and PDF GET/HEAD/single-range reads use this endpoint. Encrypted files are checked for integrity before any content is sent. Large or repeated PDF ranges have a host-dependent CPU cost. The plugin does not create public plaintext thumbnails or decrypted disk caches.

### Existing Attachments and HTTP Protection

**Upgrading does not automatically move or re-encrypt historical attachments.** Legacy files and previously converted encrypted files keep their compatible authorized read paths. There is no built-in manual or automatic legacy encryption migration.

Since v0.4.3.70, ShinseiFlow attempts to configure HTTP denial rules in the dedicated `tcarm-applications/` directory. Initialization also runs on the first WordPress request after an update, without reactivation. Direct static-file requests do not initialize WordPress, so visit a WordPress page before testing protection. This does not change the ordinary Media Library or shared approval-download files outside the dedicated directory.

**A written rule is not proof that HTTP access is blocked.** Apache 2.4 and compatible LiteSpeed setups must allow the relevant `.htaccess` directives. Standalone Nginx ignores `.htaccess` and needs equivalent host-side restrictions. With harmless test files, verify that anonymous GET, HEAD, and Range requests return **403, not 500**, while authorized previews still work. Review child-directory overrides, alternate URLs, proxies, object storage, and CDN caches separately.

Old plaintext URLs may remain exposed if the host does not enforce protection. Previously cached or downloaded copies cannot be revoked by an origin rule. Do not assume that all attachments are encrypted or protected solely because the plugin was updated.

### Encryption Key Backup and Recovery

Each site has a separate random encryption key, independent of WordPress salts. Key backup and restoration require HTTPS and the `manage_options` capability. Keep private, separate backups of the database, uploads, and key before site migration or recovery. Never publish a key backup or commit it to a repository.

**Losing the only usable key makes the affected encrypted files unrecoverable.** The plugin's key-import and recovery workflow also requires trusted database attachment records; importing a key alone is not a recovery path for orphan-only ciphertext. This is server-side storage encryption, not end-to-end encryption, and it does not protect against an attacker who controls both the database and key.

Soft deletion retains attachments for restoration but blocks applicant access. Deactivation retains files, records, and keys. Uninstall follows the data-retention setting. If deletion or attachment cleanup cannot complete safely, files and recovery information may remain for retry; do not manually discard the only recovery records.

## Multilingual Support

ShinseiFlow includes its own multilingual configuration system for application forms, frontend labels, messages, Consent items, and other configurable content. It supports Japanese (`ja`), English (`en`), Traditional Chinese (`zh-Hant`), Simplified Chinese (`zh-Hans`), and Korean (`ko`).

Dropdown, radio, and checkbox-group choice labels can be translated while sharing the same stored values across languages. Missing choice translations fall back to the original label; translating a label does not rewrite existing application values.

The plugin is also internationalized for the standard WordPress translation system. Frontend content language settings and the WordPress interface locale are separate.

The WordPress.org release package does not bundle `.po` or `.mo` files. WordPress interface language packs are managed and distributed through [translate.wordpress.org](https://translate.wordpress.org/), subject to translation availability. Historical translation files retained in this repository are not a guarantee of current-version coverage.

## Optional External Services

ShinseiFlow can integrate with optional external services when explicitly configured by an administrator.

### Cloudflare Turnstile

Cloudflare Turnstile provides optional bot protection for selected frontend forms. It is disabled by default. To use it, create a Cloudflare account and Turnstile widget, configure the public Site Key and private Secret Key, select the protected forms, and enable the feature.

When the widget is displayed, Cloudflare processes the visitor's IP address and browser signals. During server-side verification, the site sends the response token, Secret Key, and detected client IP address to Cloudflare. That verification request does not include application field values or uploaded files. Turnstile is not a substitute for applicant email verification.

### AI-assisted Translation

Optional AI-assisted translation is available for configurable form and interface content, including field labels, descriptions, placeholders, choice labels, and Consent items.

Supported integrations include OpenAI and Google Gemini and require administrator configuration. Form Builder translation fills empty fields in the selected target-language tab without overwriting existing translations or changing choice values. Review the suggestions and save them manually.

AI requests are initiated by an administrator and send the configured translation text, not applicant submissions automatically. For full information about service endpoints, transmitted data, terms, and privacy policies, see the plugin's [readme.txt](readme.txt).

## Documentation and Support

Project website, documentation, support information, and issue reporting:

https://labs.tungchi.jp/shinseiflow/

## WordPress.org

Download the latest stable release from the WordPress.org Plugin Directory:

https://wordpress.org/plugins/shinseiflow-application-review/

## Project Status

- Current version: **0.4.3.72**
- Published on the [WordPress.org Plugin Directory](https://wordpress.org/plugins/shinseiflow-application-review/)
- Compatible with WordPress 6.5 and later
- Tested with WordPress 7.1
- Internationalization-ready for WordPress.org community translations
- Email-verified applicant lookup, viewing, and permitted resubmission supported
- Automatic encryption for new attachments; historical formats retained
- Multilingual form, choice-label, Consent, frontend label, and message configuration supported
- Optional Cloudflare Turnstile integration available
- Optional AI-assisted translation available for configurable content

The latest stable release is available from the WordPress.org Plugin Directory. GitHub is used for source code, development, issue tracking, and project documentation.

## Release History

The official [readme.txt](readme.txt) records v0.4.3.26 through v0.4.3.72. Earlier history, through v0.4.3.25, remains in [changelog.txt](changelog.txt). Both histories are retained; this README does not replace them.

## Development Philosophy

ShinseiFlow is designed with long-term maintainability, usability, privacy, security, and WordPress compatibility in mind.

AI is used as a development assistant, while feature planning, architecture, testing, security review, usability decisions, and release quality are reviewed manually.

The goal is not simply to generate code, but to build a stable, maintainable, and practical WordPress plugin.

## Support the Project

ShinseiFlow is independently developed and maintained as an open-source project.

If ShinseiFlow has been helpful to you or your organization, you can support continued maintenance, documentation, WordPress compatibility updates, and future improvements:

https://labs.tungchi.jp/support-the-project/

Support is completely optional. ShinseiFlow remains free and open source.

## License

ShinseiFlow is licensed under the GPL-2.0-or-later license.

Copyright © Casper Yeh
