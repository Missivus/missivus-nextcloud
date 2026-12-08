# Changelog

All notable changes to Missivus for Nextcloud. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

- ci: GitHub builds the release tarball and attaches it to the Release with its SHA-256.

## [0.2.1] — 2026-12-08

### Fixed

- Settings page: error and success messages are readable on Nextcloud 33 and 34, in light and
  dark themes. They used Nextcloud's background shades as text colours. Long error text now wraps
  inside the failure banner.
- Shared-mailbox alias wording, in the app, its translations (es, fr, it, pt_PT) and the docs:
  Microsoft does not officially support sending from an alias of a shared mailbox. It worked in our
  test in December 2026, but that may change. A user mailbox is the supported setup.

### Security

- The vendored Graph transport is resynced, unedited, to missivus-matomo v1.0.1. What changes in
  error output (settings page, `occ`, log): Microsoft's error bodies are redacted **before** they are
  shortened, so part of a secret can no longer survive at the cut-off, and the AADSTS code in
  Microsoft's error link (`…/error?code=…`) stays visible instead of being redacted.

### Documentation

- Rolling back needs `occ upgrade`; without it the whole Nextcloud shows "upgrade required".
- Method A (RBAC for Applications): `Enable-OrganizationCustomization` is a one-time prerequisite in
  tenants that were never customised. The exact errors and the waiting time are in the guide.
- A 403 with an empty permission list must not be "fixed" by granting tenant-wide `Mail.Send`.
- Why to set `mail_from_address`/`mail_domain` (Reply-To on password-reset emails), and which display
  name recipients see with an alias.
- Security review: Exchange refused a From address that is not an alias in a live test.

## [0.2.0] — 2026-12-08

### Added

- Optional **From address** (`from_address`): send with a different address in the From header
  than the mailbox the Graph call and the Exchange scope target. Intended for an alias of the
  configured mailbox — the Graph URL keeps the mailbox identity, only the From header changes.
  Settable on the settings page, in `config.php`, or with
  `occ config:app:set missivus from_address --lazy --value=…`. Requires `SendFromAliasEnabled` in
  Exchange and a **user** mailbox (Microsoft does not support sending from an alias of a shared
  mailbox). Left empty, behaviour is unchanged from 0.1.1: From is forced to the mailbox.
- Exchange's `ErrorSendAsDenied` is now explained instead of surfacing as a bare error: when a From
  address is configured, the settings page, the log, the test button and `occ missivus:test` name
  the From address and the mailbox and give both usual causes (the alias is not on that mailbox, or
  `SendFromAliasEnabled` is off). The redacted Graph response stays attached.
- An invalid `from_address` — however it got there (`occ config:app:set`, `config.php`) — is
  reported as a configuration problem and stops the send before any request to Microsoft. The
  settings page already rejected it on save.
- `occ missivus:status` shows `from_address`.
- Install guide: **RBAC for Applications in Exchange Online** is now the recommended way to scope
  `Mail.Send` (and `Mail.ReadWrite` for attachments over ~3 MB) to one mailbox; the Application
  Access Policy stays as the legacy alternative. New "Upgrading from 0.1.1" section (App Store,
  tarball and `occ` steps), alias instructions, the user-mailbox requirement for alias sending, an
  `ErrorSendAsDenied` troubleshooting row, and matching FAQ and security-review text.
- Translations (es, fr, it, pt_PT) for the new and reworded strings.

### Changed

- **Forced-From behaviour when a From address is configured.** A message that asks for the Sender
  mailbox itself as its From address is treated as the same identity as the From address: it gets
  the From address, with no forced-From warning and no Reply-To. A message asking for any *other*
  address is handled as in 0.1.1: From is forced to the From address, the requested address is kept
  as Reply-To, and a warning naming both is logged. With no From address configured nothing
  changes from 0.1.1.
- The forced-From warning now says to point `mail_from_address`/`mail_domain` at the From address.
- Wording: the mailbox is described as the Graph/Exchange-scope target rather than "the shared
  mailbox every message is sent from"; a licensed user mailbox is as valid a target as a shared
  mailbox (and the only one that supports alias sending).
- The repository moved to the Missivus GitHub organisation
  (github.com/Missivus/missivus-nextcloud). Links point there; the old address redirects.
- ci: the release workflow now creates the Release with GitHub's own gh CLI instead of the
  third-party softprops/action-gh-release (supply-chain hardening). No change to the plugin.

## [0.1.1] — 2026-08-19

### Fixed

- docs: correct SMTP retirement timeline; copyright headers; contact addresses; stale version
  strings.

## [0.1.0] — 2026-08-18

First release. The third Missivus platform, after
[Matomo](https://github.com/Solvetus/missivus-matomo) and
[WordPress](https://github.com/Missivus/missivus-wordpress): the same Graph transport class,
vendored byte-identical from missivus-matomo v0.1.4 (which includes the endpoint-URL redaction
fix from its issue #1), behind a Nextcloud-native seam.

### Added

- The seam: Missivus registers a replacement for Nextcloud's `IMailer` service in the server
  container at app boot — a decorator around core's own mailer, so message construction,
  templates and address validation stay exactly Nextcloud's while `send()` goes through
  Microsoft Graph (`sendMail` with application permissions, client credentials, one shared
  mailbox). Core system mail (password resets, share notifications, activity digests, admin
  alerts) and every app that sends through the mailer are covered; a boot failure degrades to
  Nextcloud's own mailer, never to no mail.
- Message conversion with full fidelity: To/Cc/Bcc with display names, Reply-To, HTML and plain
  bodies, regular and inline attachments, and the draft → upload-session path for attachments
  over Graph's ~3 MB inline ceiling. From is always forced to the configured shared mailbox —
  a differing requested sender is kept as Reply-To and logged with both addresses. Headers Graph
  cannot carry (`Auto-Submitted`, `List-Unsubscribe`) are dropped with a warning naming them.
- Client secret and certificate (PS256 client assertion; RS256 escape hatch) authentication;
  tokens cached in Nextcloud's distributed cache with a five-minute safety margin.
- Admin settings section with every setting, a write-only sensitive-flagged secret, an inline
  test-email button (OCS endpoint, admin + CSRF), the most recent delivery failure surfaced on
  the page, and the external-services disclosure.
- `config.php` override tier: a `missivus` array wins over the database, shows as
  "Set in config.php" in the UI, and a file-managed secret is never written to appconfig.
- `occ missivus:test <address>` (sends without the fallback, loud exit 1 with the redacted
  Microsoft error) and `occ missivus:status` (resolved configuration and sources — never
  secrets — plus the last failure).
- Fallback to Nextcloud's own mailer, **off by default**; every Graph failure is logged at error
  level and recorded for the settings page whichever way the switch points.
- Translations: PT-PT, FR, ES, IT (AI-produced, human-reviewed).

### Security

- The issue-#1 lesson applied from day one: every string that reaches a log, an OCS response,
  `occ` output or the settings page passes one final redaction sweep, including error text built
  from operator-supplied base URLs. The test suite drives poisoned `graph_base_url` /
  `login_base_url` values through the real failure path and asserts the credentials embedded in
  them leak nowhere.
- The master switch is stored apart from Nextcloud's own per-app `enabled` flag (which core sets
  to `yes` on app enablement) — caught in the release smoke test on the official Docker image,
  where the app would otherwise have considered itself switched on at install.

### Tests

- 62 PHPUnit tests / 221 assertions against mocked Graph; Psalm clean at the app-template level;
  `php -l` clean on PHP 8.2 (the floor) over every shipped file; smoke-run on the official
  `nextcloud:34.0.3` Docker image — app enabled via `occ`, settings page rendered authenticated,
  `occ missivus:test` failing loudly with the real `AADSTS90002` body, and a core password-reset
  email provably routed through the seam.

[0.2.0]: https://github.com/Missivus/missivus-nextcloud/releases/tag/v0.2.0
[0.1.1]: https://github.com/Missivus/missivus-nextcloud/releases/tag/v0.1.1
[0.1.0]: https://github.com/Missivus/missivus-nextcloud/releases/tag/v0.1.0
