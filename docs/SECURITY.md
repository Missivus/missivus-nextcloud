# Security review — Missivus for Nextcloud

Standing review, last updated **2026-12-09** (v0.3.0). Scope: this app's code and configuration
surface. The vendored transport (`lib/Vendor/Solvetus/Missivus/`) inherits the review of its
upstream, [missivus-matomo `docs/SECURITY.md`](https://github.com/Missivus/missivus-matomo/blob/main/docs/SECURITY.md);
its findings 1–3a, 12 and 14 apply here unchanged and are not repeated in full. Its findings 13 and
15 were about Matomo's adapter; this app's own versions of them are findings 13 and 12 below.

Report vulnerabilities to `security@missivus.com`. Please do not open a public issue until a fix
is out.

| # | Finding | Status |
| --- | --- | --- |
| 1 | Credentials in requests to Microsoft only, always over verified HTTPS | Inherited, verified |
| 2 | Token cached with expiry margin; never logged | Inherited, verified |
| 3 | Three-layer redaction incl. operator-URL error text (issue-#1 lesson) | Inherited, verified + covered by this app's own tests |
| 4 | Admin-only settings and endpoints | Enforced |
| 5 | CSRF on every endpoint | Enforced |
| 6 | Secrets write-only, sensitive-flagged, never redisplayed | Enforced |
| 7 | config.php-managed values never written to the database | Enforced |
| 8 | Output escaping in templates and results | Enforced |
| 9 | Token residency in the distributed cache | Accepted, documented |
| 10 | Secret at rest in appconfig | Mitigated, not eliminated |
| 11 | Unthrottled admin test emails | Accepted, documented |
| 12 | Redirects were followed with credentials (≤ 0.2.1) | **Fixed in 0.3.0** |
| 13 | A failed send's full detail was repeated by Nextcloud and the calling app (≤ 0.2.1) | **Fixed in 0.3.0** |

## Enforced and verified

**4 — Admin only.** Both OCS endpoints (`saveSettings`, `testEmail`) carry neither
`#[NoAdminRequired]` nor `#[PublicPage]`, so Nextcloud's AppFramework default — full admin — is in
force; the settings page is registered through `<settings><admin>`, which Nextcloud only renders
for admins. A unit test pins by reflection that no opt-out attribute ever appears on those methods.

**5 — CSRF.** Neither endpoint carries `#[NoCSRFRequired]`; Nextcloud's request-token check applies
to every call. The settings JavaScript sends the token; the same reflection test pins the absence
of the opt-out.

**6 — Write-only secrets.** The client secret and certificate passphrase are stored through
`IAppConfig` with `sensitive: true` (encrypted at rest, excluded from `occ config:list` dumps).
They are never sent to the page — the template renders empty password inputs and only a
"Saved — enter a new value to replace it" hint; `occ missivus:status` prints `set`/`(not set)`,
never a value. An empty submission keeps the stored value; a value with whitespace/control
characters or over 1024 bytes is rejected with a message that does not echo it.

**7 — config.php tier.** A value in the `missivus` array of `config.php` wins over the database,
renders disabled ("Set in config.php"), and its posted value is *discarded* on save — a
file-managed secret can never be copied into appconfig by a UI action. Covered by tests.

**8 — Escaping.** Templates print through Nextcloud's `p()` (HTML-escaped); the one deliberate
`print_unescaped` carries only a fixed translated string with a fixed anchor. The settings
JavaScript writes results with `textContent` only — a Microsoft error body is never interpreted as
markup.

**3 (this app's share) — Redaction.** Every string that can leave the process — log lines, the OCS
test response, `occ` output, the settings-page failure notice — passes the transport's `Redactor`
as a final pass, with the current credential literals loaded. The suite drives poisoned
`graph_base_url`/`login_base_url` values through the real failure path and asserts the embedded
credentials reach neither the log, the exception, nor the recorded failure; an Entra body echoing
the configured secret is redacted everywhere.

## Fixed in 0.3.0

### 12. Redirects were followed with credentials — Low–Medium

`Adapter\HttpClient` sent every request through Nextcloud's `IClientService` without
`allow_redirects`. Nextcloud 33 and 34 hand out Guzzle 7 with its default redirect middleware, so a
3xx with a `Location` was followed. Nextcloud's own redirect check only looks at the target host when
`allow_local_remote_servers` is off, and it lets any public host through.

What reached the host a redirect named was measured against 0.2.1 on Nextcloud 33 and 34, with
two TLS hosts on the loopback interface and `allow_local_remote_servers` on (the case with no host
check at all):

- A **307 or 308** from the token endpoint repeated the token request, **client secret included**.
  From Graph it repeated the request body: the message, or a 3.2 MB upload chunk.
- A **301, 302 or 303** was followed as a request without a body; the tenant and the mailbox were
  still in the URL.
- Guzzle drops the `Authorization` header when the host changes, so the access token stayed behind.
- In every case the send then went through as if nothing had happened.

Microsoft does not redirect these requests and they go over verified TLS, so this needed a
compromised or misconfigured endpoint, proxy or base-URL override.

**Fix.** Every request now carries `allow_redirects => false`, which Nextcloud passes to Guzzle
unchanged. A 3xx is a failed send. Its message names the host and the status, never the path or
the redirect target.

**Gates.** `tests/Unit/RedirectGateTest` runs the matrix against a client that follows redirects
the way Guzzle does. `tests/Integration/run-gates.sh 33|34` runs it against the real Nextcloud
client, in Docker without network: host A redirects each step of a send (token, sendMail, draft,
upload session, upload, draft send) with 301, 302, 303, 307 and 308. Host B receives nothing in
all 30 sends. Both gates failed on 0.2.1 before the fix.

### 13. A failed send's detail was repeated where it did not belong — Low

When a send failed, 0.2.1 threw an exception carrying Microsoft's (redacted) answer, which names the
tenant, the application and the mailbox. What Nextcloud then did with it was checked on Nextcloud 34
with a non-admin user and an anonymous visitor:

- **Password reset** (anonymous): Nextcloud answers "success" whatever happens and shows nothing.
- **A note on a share by email** (non-admin): the user sees "Failed to update share."
- **The log**: the detail was written twice per failed send, once by Missivus and once more by
  Nextcloud core or `files_sharing`, which log the exception's message. Missivus's own line also
  carried the email's subject, which can be user content.

So no screen in Nextcloud itself showed the detail to a non-admin. But any app that shows the
exception's message to its user would have shown it.

**Fix.** Missivus now throws a generic, translated message with a random 8-character reference:
"The email could not be sent. An administrator can find the details in the Nextcloud log
(reference: …)". The exception has no status, no response body and no previous exception. The
detail is logged **once**, under the same reference, without the subject, and shown on the settings
page. The test button and `occ missivus:test` are for administrators and still show the full
(redacted) detail. The public error is used for everything else.

**Gate.** `tests/Integration/run-gates.sh` creates a non-admin user who shares a file by email,
makes Graph refuse, then changes the share's note and asks for a password reset anonymously. It
checks that neither response names the tenant or the application, that exactly one log line per
failed send carries the detail, that the line comes from Missivus with a reference, and that
Nextcloud's own line repeats only the reference. On 0.2.1 it found four detailed lines, two of them
from `files_sharing` and core.

## Accepted risks, with reasons

**9 — Token in the distributed cache.** Access tokens live in Nextcloud's distributed cache
(Redis/APCu/whatever the admin configured) for their lifetime minus a margin. Anyone who can read
that cache can send mail as the configured mailbox for up to an hour — but such an attacker can
already read Nextcloud's config and secrets, so the cache adds no new trust boundary. Fetching a
token per message would double Microsoft round-trips for no real gain.

**10 — Secret at rest.** The secret is stored via `IAppConfig` `sensitive`, which Nextcloud
encrypts with the instance secret in `config.php`. An attacker with both the database and
`config.php` can recover it — the same class of attacker who owns the instance outright. Operators
who want the secret out of the database entirely use the `config.php` tier (finding 7) or the
certificate method with a root-owned PEM.

**11 — Unthrottled test emails.** The test endpoint sends a real email per click and is not rate
limited. It is admin-only and CSRF-protected; an admin who wants to send email quickly has `occ`
anyway. Not worth a throttle's complexity.

## The Nextcloud seam, from a security angle

The app replaces the `IMailer` service in the server container from `boot()`. That is a
capability every enabled app's code path has (apps run with server-side privileges in-process);
Missivus does not widen it. The replacement delegates message construction and validation to
core's own mailer, so no parsing surface is re-implemented. If the boot wiring fails for any
reason, the error is logged and core's mailer remains untouched — failure degrades to "mail works
as before", never to "no mail" and never to "mail through an unexpected path".

The optional `from_address` setting changes only the From header. The Graph call and the Exchange
scope — the RBAC for Applications role assignment, or the Application Access Policy — still target
`sender_mailbox`, and Exchange enforces that scope per mailbox under either method. In a live
test in December 2026 (one tenant, RBAC for Applications), Exchange refused a From address that was
*not* an alias of that mailbox with `ErrorSendAsDenied`, and nothing was delivered. That check is
Exchange's; Missivus does not rely on it.

When Exchange answers `ErrorSendAsDenied` and a From address is configured, Missivus replaces the
bare error with a message naming both addresses and the two usual causes (the alias is not on that
mailbox, or `SendFromAliasEnabled` is off). The redacted Graph response stays attached, and the
message goes through the same redaction pass as every other failure. `from_address` is validated as
an email address when saved in the UI and again before every send, so an invalid value set through
`occ config:app:set` or `config.php` stops the send before any request to Microsoft.

Scoping reminder: Exchange adds RBAC role assignments and Entra-consented permissions together. A
tenant-wide `Mail.Send` consent in Entra therefore cancels out an RBAC scope for the same app; the
install guide says not to grant it there when using RBAC for Applications.

## Not in scope

- Compromise of the Microsoft tenant or the Entra app registration itself.
- A hostile Nextcloud administrator: an admin can already read `config.php` and send mail.
- The delivery fate of a message after Graph returns 202.
