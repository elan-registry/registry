# Email System

> **Maintainer:** Registry maintainer.
> **Repository review:** 2026-09-27.
> **Review triggers:** Email plugin, API, webhook, DNS, or account changes.
> **Claim scope:** Plugin behavior is a repository fact. Brevo plan, tenant,
> sender, DNS, and webhook settings are live settings. No live vendor check is
> recorded here. Record the date and evidence when you check those settings.

The Lotus Elan Registry uses Brevo (formerly Sendinblue) as its transactional email service
for production and staging environments. This document covers account setup, configuration,
troubleshooting, and the developer API.

## Overview

Brevo provides reliable email delivery via HTTP API. We chose Brevo because
A2 Hosting blocks outbound SMTP ports; Brevo uses port 443 (HTTPS) which is
always open.

**Plugin location:** `usersc/plugins/sendinblue/`

**Plugin version:** The registry uses the upstream plugin unmodified. It needs
version 1.8.0 or later. Git tracks no file under `usersc/plugins/sendinblue/`
(the whole plugin is gitignored), and the project has no fork of the plugin. Install and
update the plugin with the plugin manager. Deploy steps are in
[DEPLOYMENT.md](DEPLOYMENT.md#brevo-sendinblue-plugin).

**How it works:** The plugin's `override.php` file globally overrides UserSpice's built-in
`email()` function. When the plugin is active, all calls to `email()` throughout the codebase
are routed through Brevo's API. When the plugin is deactivated, UserSpice's native
PHPMailer-based `email()` is used instead.

**Architecture decision:** See
[ADR-012: Adopt Brevo for Transactional Email Delivery](adr/ADR-012-adopt-brevo-for-transactional-email-delivery.md)
for the full rationale and evaluation of alternatives.

## Brevo Account Setup (One-Time)

Follow these steps for a fresh Brevo account:

1. Create an account at [brevo.com](https://brevo.com)

2. Generate an API key:
   - Log in to Brevo
   - Go to My Profile → Settings → SMTP & API
   - Click API keys & MCP
   - Click Generate a new API key
   - Copy the key to a secure location

3. Add a sender:
   - Go to My Profile → Settings → Senders/Domains/IP
   - Click Senders
   - Click Add Sender
   - Enter the sender name and email address (e.g., `Lotus Elan Registry <noreply@elanregistry.org>`)

4. Add the sending domain:
   - Go to My Profile → Settings → Senders/Domains/IP
   - Click Domains
   - Click Add a Domain
   - Enter your domain (e.g., `elanregistry.org`)

5. Add DNS records:
   - Brevo displays the DNS records you must add to your registrar
   - Copy each record:
     - One TXT record (Brevo domain ownership verification)
     - Two DKIM records (email authentication)
     - One DMARC record (email policy)
   - Add all records to your DNS provider (typically your domain registrar)

6. Verify DNS configuration:
   - Return to Brevo
   - Click Check Configuration
   - Brevo confirms all records are detected and propagated
   - DNS propagation may take several minutes; wait and retry if needed

Once verified, your account is ready for the registry to use.

## Plugin Configuration

After your Brevo account is set up and DNS is verified:

1. Log in to the registry admin panel
2. Go to Admin → Plugins
3. Click Configure Brevo
4. Enter the API key from the account setup above
5. Set the sender name (display name for "From" field)
6. Set the sender email address (must match a verified sender in Brevo)
7. Set the reply-to address (where replies to registry emails should go)
8. Click Save Configuration
9. Set Tag untagged mail to "Calling file name". See
   [Mail Tags](#mail-tags).
10. Click Activate Override to route all `email()` calls through Brevo
11. Click Test Email to send a test message to your email address and verify end-to-end delivery

## Mail Tags

Brevo tags let the registry tell verification mail from all other mail. The
tag `car_verification` (`AppConstants::VERIFICATION_EMAIL_TAG`) marks
verification mail. The webhook receiver and the reconciliation job do not
filter events by tag. They use the tag for one purpose only: the unmatched
recipient counter counts an event only when it carries this tag. See
[Brevo Webhook Receiver](#brevo-webhook-receiver-1887).

The tag `send-owner-email` (`AppConstants::OWNER_CONTACT_EMAIL_TAG`) marks
owner contact mail. The soft-bounce count reads it from
`plg_sendinblue_messages.tags` and skips that mail (#2460).

### The `tags` option

The `email()` override in plugin 1.8.0 and later accepts `$opts['tags']`. The
value is a string or an array of strings. A tag that the caller passes always
wins.

```php
// Explicit tag: used for verification mail
email($to, $subject, $body, ['tags' => AppConstants::VERIFICATION_EMAIL_TAG]);
```

### The "Tag untagged mail" setting

The plugin setting "Tag untagged mail" (`plg_sendinblue.tag_mode`) tags mail
that has no explicit tags.

| Value | Option label | Effect |
| --- | --- | --- |
| `off` | Off (no tag) | Default. Untagged mail has no tag. |
| `fixed` | Fixed tag | Every untagged message gets the text in `tag_fixed`. |
| `caller` | Calling file name | The tag is the base name of the file that called `email()`, without `.php`. |

The registry uses `caller`. The plugin function `sendinblueTagFromFile()`
(`usersc/plugins/sendinblue/functions.php`) builds the tag. It removes every
character outside `A-Za-z0-9_.-` and cuts the result to 64 characters. The
setting is database state. Set it once for each environment. Later deploys keep
it. Without it, all mail except verification and owner contact mail has no tag.

### Tags in `caller` mode

| Mail | Calling file | Tag |
| --- | --- | --- |
| Car verification | `usersc/classes/Car/CarVerificationSendService.php` | `car_verification` (explicit) |
| Feedback form | `app/api/contact/send-feedback.php` | `send-feedback` |
| Owner contact form | `app/api/contact/send-owner-email.php` | `send-owner-email` (explicit) |
| Admin contact | `app/admin/includes/process-admin-contact.php` | `process-admin-contact` |
| Transfer notices | `usersc/classes/Transfer/TransferEmailService.php` | `TransferEmailService` |
| Registration recovery | `usersc/classes/RegistrationRecoveryNotifier.php` | `RegistrationRecoveryNotifier` |
| Join | `usersc/join.php` | `join` |
| Account settings | `usersc/user_settings.php` | `user_settings` |
| Password reset | `users/forgot_password.php` | `forgot_password` |
| Passwordless login | `users/passwordless.php` | `passwordless` |
| Re-authentication | `users/reauth.php` | `reauth` |
| Resend verification link | `users/verify_resend.php` | `verify_resend` |
| Admin user manager | `users/views/_admin_user.php`, `users/views/_admin_users.php` | `_admin_user`, `_admin_users` |
| Admin test email | `users/views/_admin_email_test.php` | `_admin_email_test` |

The owner contact endpoint passes `AppConstants::OWNER_CONTACT_EMAIL_TAG`
(`send-owner-email`) as `$opts['tags']`. The soft-bounce count reads this tag
from `plg_sendinblue_messages.tags`. An explicit tag stays when `tag_mode` is
`off`. Do not change the value without a data migration, because stored rows
keep the old tag.

Core `users/join.php` and `users/user_settings.php` also call `email()`. Their
tags are `join` and `user_settings`. To find new callers, run
`grep -rn "email(" app usersc users --include='*.php'`.

The webhook and the reconciliation job apply events of all registry mail
(#2359). They no longer filter by tag, so a missing tag never hides an event.

## Environment Setup

### Production and Staging

Both `elanregistry.org` and `test.elanregistry.org` use the same Brevo account and API key. The sendinblue plugin
needs no environment-specific configuration.

Each environment has its own outbound webhook and its own `BREVO_WEBHOOK_TOKEN`. Because the account is shared, Brevo
sends each event to both webhooks (see [The "Ours?" Step](#the-ours-step)). Keep the test webhook disabled in the
Brevo dashboard. Enable it only for an email test on test, and disable it again after the test. The production
webhook stays enabled. To register a webhook, see
[DEPLOYMENT.md](DEPLOYMENT.md#migration-that-keys-email-events-by-user-2358).

### Local Development

Two options are available, depending on your development need. The plugin
state picks the path. With the Brevo plugin and its override active, `email()`
goes to mock-brevo (Option B). With the plugin deactivated, UserSpice's
PHPMailer `email()` sends the mail (Option A). In Option A, the Verification
tab reports Brevo not ready, so verification cannot be turned on or send.

#### Option A: Mailtrap (Simpler—Recommended for Most Work)

Use Mailtrap to capture all email without touching the Brevo code path:

1. Create a Mailtrap account at [mailtrap.io](https://mailtrap.io)
2. Get your Mailtrap SMTP credentials from the project inbox settings
3. In the registry admin panel, go to Admin → Plugins
4. Deactivate the Brevo plugin
5. Go to Admin → Settings → Email and update the SMTP settings with your Mailtrap credentials
6. All emails sent locally will be captured in Mailtrap's inbox for inspection

**What this tests:** UserSpice's native PHPMailer email path (the code path
when the Brevo plugin is deactivated). This is sufficient for most UI
development and general testing, but it does not exercise the actual Brevo
HTTP API code in `usersc/plugins/sendinblue/override.php` and
`functions.php`.

To switch back to Brevo: re-enter the Brevo API key in the plugin configuration and reactivate the override.

#### Option B: mock-brevo (Advanced—When Testing the Brevo Integration Itself)

Use mock-brevo (a local Docker Compose service) when you need to test code
that calls the real Brevo HTTP API. It mirrors production behavior locally,
without calls to the real Brevo API. See
`docs/development/ENVIRONMENT.md`'s "Docker Dev Environment" section for the
image and version it runs, and for how to pick up a new release.

**What routes to mock-brevo:**

With the prerequisites below, all Brevo traffic from the app goes to
mock-brevo:

- The plugin's sends from `email()` (Test Email, password reset, and so on)
- The plugin's delivery-status checks
- `usersc/classes/Cron/BrevoEventReconciliationClient.php`
- `usersc/classes/Cron/BrevoSuppressionSyncClient.php`

The two cron clients call `BrevoDevOverride::hostOverride()` before they build
their API client. The plugin does not know `BREVO_API_HOST`. Instead,
`BrevoDevOverride::applyToSdk()` sets the host on the Brevo SDK's shared default
`Configuration` object. The plugin gets the same object and only sets the API key
on it, so the mock host stays. `usersc/includes/rate_limits_dev_override.php`
makes this call. `usersc/includes/loader.php` loads that file on each request.

`applyToSdk()` does nothing when `US_ENVIRONMENT` is not `development`, when
`BREVO_API_HOST` is empty, or when the plugin's `vendor/` directory is absent.
If it fails, it logs an `EmailError` message.

**Warning:** Without `BREVO_API_HOST` in `.env`, local mail goes to the REAL
Brevo with the API key saved in the plugin. Use a dummy key locally.

**Prerequisites:**

1. `US_ENVIRONMENT=development` must be set in `.env`. `BrevoDevOverride`
   checks it before it applies `BREVO_API_HOST`.
2. `BREVO_API_HOST=http://mock-brevo:8080/v3` must be set in `.env`
   (see `.env.example`).
3. The sendinblue plugin 1.8.0 or later is installed and its override is
   active. Save a dummy API key. See
   [ENVIRONMENT.md](ENVIRONMENT.md#brevo-plugin-local-setup).

**Setup:**

The mock-brevo service is always included in the Docker Compose stack
(`docker-compose.yml`). When you run `docker compose up`, it starts
automatically alongside the `app`, `db`, `phpmyadmin` and `landing` services. See
`docs/development/ENVIRONMENT.md`'s "Docker Dev Environment" section for the
full Docker setup.

To send a test email from the app, use Admin → Plugins → Brevo Sendinblue →
Test Email. The message shows in the mock-brevo inbox.

To send a test email straight to mock-brevo, bypassing the app's send path:

```bash
docker compose exec -T -u www-data app curl -s -X POST http://mock-brevo:8080/v3/smtp/email \
  -H 'api-key: local-test' \
  -H 'Content-Type: application/json' \
  -d '{"sender":{"email":"test@example.com"},"to":[{"email":"owner@example.com"}],"subject":"mock-brevo test","htmlContent":"<p>hello</p>"}'
```

A response with a `messageId` means mock-brevo accepted the message. It then
shows in the web inbox.

To check what the app, the reconciliation client, or the suppression-sync
client sent or received, read the logs:

- Via logs: `docker compose logs mock-brevo` (shows all HTTP requests and responses)
- Via web UI: open the checkout's `MOCK_BREVO_HOST_PORT` to browse
  received emails. The port table and the landing page link are in
  `ENVIRONMENT.md`'s "Docker Dev Environment" section.

**Important:** mock-brevo is for development only. Its database
(`MOCK_BREVO_DB_PATH`) is on the named volume `brevo-data`, so test emails
stay after `docker compose restart`, `stop`, `down` and `up`. To clear it,
remove the container and the volume. The volume name has the Compose
project name in front of it (`registry_brevo-data` for `Registry/`):

```bash
docker compose rm -s -f mock-brevo
docker volume rm registry_brevo-data
docker compose up -d mock-brevo
```

Do not use `docker compose down -v` for this. It also removes `db_data`,
the local database. Production and staging behavior are completely unaffected by
the `BREVO_API_HOST` override; that environment variable only takes effect
when `US_ENVIRONMENT=development`.

## Verification System Feature Switch

The Lotus Elan Registry uses a feature switch to gate verification email
sends. The switch stops only the send batch. It does not stop event writes.
An administrator turns it on only after Brevo is confirmed operational.
Cron readiness is not a gate. It is an advisory indicator, because a stalled
cron transport delays reminders and does not stop them for good.

**What the switch gates:**

| Part | With the switch off |
| --- | --- |
| `SendVerificationBatchJob` (`run()` and `runNow()`) | Sends nothing. A refused `run()` does not change `er_cron_job_runs.last_run_at`. |
| Brevo webhook (`app/api/webhooks/brevo.php`) | Runs. It records events and sets flags. It does not read the switch (#2359). |
| `BrevoEventReconciliationJob` (backfill and prune) | Runs. |
| `BrevoSuppressionSyncJob` | Runs. |
| `RetentionPurgeJob` | Runs. |
| Manual "run now" paths of both Brevo jobs | Run. |

Among the cron jobs, only the send batch honours the switch. The prune, the
reconciliation, the suppression import and the retention purge must run while
sends are off. They read from Brevo or delete old records, and write the
registry's own records. They send no email.
`AbstractCronJob::refusesWhileSwitchOff()` makes the choice. The default
returns `false`. The send batch overrides it. See
[DEPLOYMENT.md, Cron Transport](DEPLOYMENT.md#cron-transport-userspice-cron-manager).

### Stop Event Writes in an Incident

Turning the switch off does not stop the webhook, the reconciliation job or
the suppression import. To stop all event writes, do these three steps.
The Verification tab shows them to every admin. An editor never sees them.

1. Set `BREVO_WEBHOOK_TOKEN` to an empty value. The webhook then refuses
   every call with 401, and Brevo retries the call later.
2. Set `er_cron_job_runs.enabled = 0` for `brevo_reconciliation` and
   `brevo_suppression_sync`. This also stops the `er_email_events` prune,
   because the reconciliation job runs it. It does not stop
   `retention_purge`. Also pause the
   `brevo-event-reconciliation-<env>` check in healthchecks.io. Otherwise it
   lapses and alerts Discord (see
   [DEPLOYMENT.md, Cron monitoring](DEPLOYMENT.md#cron-monitoring-healthchecksio)).
3. Do not use Run Now for the two Brevo jobs, `27-Reconcile-Brevo-Events.php`
   or `28-Reconcile-Brevo-Suppressions.php`. These paths read neither the
   switch nor `enabled`. Run Now for the send batch still reads the switch.

After the incident, restore the token and set `enabled = 1` for both jobs.
The paused check resumes at the next ping.
Reconciliation must run within 48 hours of the empty token. The job fetches
the last 48 hours only. An event that Brevo stops retrying and that is older than 48
hours is not recovered by the nightly run.

### VerificationSettings Class

**Location:** `usersc/classes/Car/VerificationSettings.php`  
**Namespace:** `ElanRegistry\Car`

The `VerificationSettings` class gates the entire verification system via a single-row `er_verification_settings` table (`enabled` column, default off).

**Key Methods:**

- `isEnabledOrNull(): ?bool` — reads the current switch state, or null when
  the read fails or the row is missing (#2572). Every production caller uses it
- `setEnabled(bool $enabled, int $actingUserId = 0): bool` — writes the
  switch; throws `VerificationConfigException` if attempting to enable while
  `brevoReady()` is false. `$actingUserId` attributes the change in the audit
  log — the class performs no session lookups itself
- `brevoNotReadyReason(): ?string` — computed live; returns `null` when Brevo
  is ready, or a message that says why it is not. The admin Verification tab
  and the 422 response of the enable toggle show this message.
- `brevoReady(): bool` — computed live; true only if `brevoNotReadyReason()`
  returns `null`. All of these conditions must hold:
  1. `plg_sendinblue` is readable
  2. `plg_sendinblue.key` is non-empty (API key configured)
  3. `usersc/plugins/plugins.ini.php` has `sendinblue = 1` (plugin active).
     UserSpice loads the override only for an active plugin. Otherwise core
     PHPMailer sends the mail without the tag.
  4. `usersc/plugins/sendinblue/override.php` exists (plugin override active)
  5. `usersc/plugins/sendinblue/info.xml` shows version 1.8.0 or later.
     Older versions drop the `tags` option, so the verification tag never
     reaches Brevo.

  A plugin update does not change `override.php`, so an older override can
  stay in place. The Verification tab does not check the content of
  `override.php`. An override kept from before 1.8.0 drops the tag, and
  readiness does not catch it (accepted risk, #2374). The bundled copy can
  also hold other fixes. After each update, open "Show file contents" under "Override
  Update Available" on the plugin page. Then click "Replace my override.php
  with the bundled version".
- `cronReady(): bool` — computed live; true if `lastCronRequestAt()` reports a
  timestamp within the last 20 minutes (2× the documented 10-minute cron
  transport interval — see
  [DEPLOYMENT.md — Cron Transport](DEPLOYMENT.md#cron-transport-userspice-cron-manager)).
- `lastCronRequestAt(): ?DateTimeImmutable` — returns the timestamp of the
  most recent cron transport hit, read from
  `er_verification_settings.last_cron_request_at`, or null if cron has never
  hit this environment. `users/cron/cron.php` writes that column via
  `recordCronRequest()` only on its non-denied path — a hit its own
  `cron_ip` allowlist denies never reaches this column at all, so there is
  no "exclude denied rows" filtering to do (unlike the `logs`-table scan
  this replaced — see #1974).
- `cronStateOrNull(): ?array{ready: bool, lastRequestAt: ?DateTimeImmutable}` —
  returns the cron readiness and the last request time from one read, or
  `null` when the cron state is unreadable. The admin Verification tab uses
  it (#2572). A failed query or a missing `id = 1` row returns `null` and
  logs one `VerificationConfigWarning` line. A `NULL` or empty column returns
  `['ready' => false, 'lastRequestAt' => null]`, which means cron has never
  run. A corrupt value returns `null`, not "never ran".
- `recordCronRequest(): bool` — writes `er_verification_settings.last_cron_request_at = NOW()`;
  called by `users/cron/cron.php` on every non-denied hit. Replaces the
  unconditional `CronRequest` log line removed by #1974 (144 rows/day/environment
  with no diagnostic value); never throws.

### Readiness Checks

Both `brevoReady()` and `cronReady()` are **computed live on every call, never
cached**. No "last checked" timestamp is stored; no periodic background
health check runs. This is an explicit design decision: status displays
always reflect current state.

**Brevo Readiness:**

- `brevoReady()` checks only that the plugin's configuration exists, the
  plugin is active, the override file is in place, and the plugin version
  is 1.8.0 or later
- It does **not** validate the API key by calling Brevo, since that would
  add latency to every status check and introduce a hard dependency on
  external availability
- The first actual API call (a verification send) will fail and log if the key is stale or invalid; those failures are the true signal

**Cron Readiness:**

- The 20-minute window is 2× the standard documented cron transport interval (10 minutes)
- If cron has never hit this environment (`last_cron_request_at` is `NULL`), `cronReady()` returns false
- If the most recent hit is older than 20 minutes, `cronReady()` returns false
- If the cron state is unreadable (a failed query, a missing `id = 1` row, or
  a corrupt value), the admin Verification tab shows a `text-bg-danger`
  "Unavailable" badge. It does not show "Stalled", and it does not show
  "no cron request has ever been logged". That text appears only when the
  row exists and `last_cron_request_at` is empty.
- A hit denied by the `cron_ip` allowlist never writes `last_cron_request_at`
  at all — it proves only that the transport reached the server, not that it
  was recognized and ran jobs

### Asymmetric Enable/Disable Gate

**Critical invariant:** `setEnabled(true)` throws
`VerificationConfigException` (HTTP 422) when `brevoReady()` is false.
**`setEnabled(false)` never throws, for any reason.**

An administrator must always be able to turn verification off, even mid-incident. Disabling the switch when Brevo is broken is the recovery path.

```php
try {
    $settings = new VerificationSettings($db);
    $settings->setEnabled(true, $userId);  // throws if brevoReady() is false
} catch (VerificationConfigException $e) {
    // The exception already logged the refusal internally; surface its
    // user-facing message in the response, for example "Verification cannot
    // be enabled. No API key is saved in the Brevo plugin."
    return ApiResponse::validationError(['enabled' => $e->getUserMessage()], $e->getUserMessage());
}

// Disabling always succeeds, regardless of readiness
$settings->setEnabled(false, $userId);  // never throws
```

### Admin UI

The verification system status appears on the Admin dashboard
(`app/admin/index.php?tab=verification`), visible to both admin and editor
roles (read-only for editor, toggle control for admin only). The status panel
and the feature switch are one collapsible panel, "System Status & Feature
Switch". It always sits directly above Automatic Sending. It is open when the
system is not healthy and collapsed when it is. See
[Dashboard Layout](#dashboard-layout-1896).

**Status Indicators:**

The System Status panel shows 7 rows in this order:

1. **Brevo ready** — badge `text-bg-success` ("Ready") if true. If the
   settings probe threw: badge `text-bg-danger` ("Not ready") with "The Brevo
   status could not be checked." plus a hint to check the system log for
   `VerificationConfigWarning`, whatever the switch state. Otherwise, if the
   switch is off, the row shows muted text "Not checked (switch is off)". If
   the switch is on: badge `text-bg-danger` ("Not ready") with the text of
   `brevoNotReadyReason()`.
2. **Cron running** — badge `text-bg-success` ("Running") with a "last seen"
   timestamp if `cronReady()` is true. Badge `text-bg-warning` ("Stalled")
   with last seen timestamp or "no cron request has ever been logged" if false.
   If the settings probe threw before it read the cron state: badge
   `text-bg-danger` ("Unavailable") with the reason "The cron state could not
   be read." plus a hint to check the system log for
   `VerificationConfigWarning`. The row does not show "Stalled" in this case,
   because the cron state is unknown. If the probe read the cron state and a
   later read threw, the row shows the real state. The row also shows
   "Unavailable" when `cronStateOrNull()` returns `null` (a failed query, a
   missing row, or a corrupt value).
3. **Webhook receiver** — badge `text-bg-success` ("Live"). Static row,
   always healthy. Records delivery events from all registry mail in real
   time; the nightly reconciliation job catches anything the webhook missed.
4. **Unmatched recipients** — shows a number. Badge `text-bg-success` if the
   counter is 0. Badge `text-bg-warning` if above 0. Badge `text-bg-danger`
   ("Unavailable") if the read itself failed. Counts verification-tagged Brevo
   events of our mail (webhook and reconciliation) whose recipient no single
   user holds (#2085, #2356, #2359). The suppression import does not count.
5. **Last reconciliation run** — shows the badge from `CronJobRunsReader`
   for the job's state, its last run time, and whether the most recent run
   failed. The job backfills
   missed events and prunes old event records. An unreadable job state
   shows "The job state could not be read, so the job may not run." A
   missing job row shows "The job has no row in er_cron_job_runs, so cron
   does not run it." Every viewer sees that detail. An admin also sees the
   next step, with each name in `<code>`: "Check the system log for
   `CronJobFailure` entries." for an unreadable state, and "Run
   `composer migrate:status`. If `20260918133038_rename_reconciliation_job`
   is applied, insert the row again." for a missing row. An editor sees no
   next step, because an editor cannot act on it (#2458).
6. **Last suppression sync run** — shows the badge from `CronJobRunsReader`
   for the job's state, its last run time, and whether the most recent run
   failed. The job imports
   suppressed contacts from Brevo. The unreadable and missing job states
   show the same detail and next step as the reconciliation row. The
   missing-row step names `20260909170000_seed_brevo_suppression_sync_cron`.
7. **Cron job failures** — shows a count. Badge `text-bg-success` if 0.
   Badge `text-bg-danger` if above 0. Badge `text-bg-danger` ("Unavailable")
   if the read failed. Shows the
   `CronJobFailure` log entries in the last 7 days across every verification
   cron job. A repeating count here means an unattended job is failing every
   night.

**Toggle Control:**

- Located on the Verification System tab
- If the settings probe threw before it read the switch state, the switch
  query failed, or the settings row is missing, the state is unknown. The
  panel shows a `text-bg-danger` "Unavailable" badge
  (`#verificationSwitchUnavailable`), with a visually hidden "Feature switch:"
  prefix for screen readers, and the reason "The switch state could
  not be read." The panel does not render `#verificationEnabledSwitch`. This
  applies to every viewer, admin and editor. An admin also sees the incident
  steps.
- If the probe read the switch state and a later read threw, the panel
  renders the switch with its real state. An admin can turn it off. Turning
  it on is blocked, because `brevoReady()` is false after a probe failure.
  When the probe did not give a Brevo reason, the reason is "Some
  verification settings could not be read."
- Disabled (with explanatory text) when current user is not admin, or when admin but attempting to enable while `brevoReady()` is false
- Label always explains which prerequisite failed if the enable direction is blocked (for Brevo, the `brevoNotReadyReason()` text)
- Disabling is never blocked — when the switch state was read, an admin can always turn the switch off

**Dashboard Banner:**

A conditional banner appears below pending-migrations alerts when `isEnabledOrNull() === true && (!brevoReady() || !cronReady())`. Severity:

- `alert-danger` if `!brevoReady()`
- `alert-warning` if `brevoReady()` is true but `!cronReady()`

The banner states which prerequisite failed and links to the Verification System tab for details.

The banner also has an unreadable state. It appears when
`VerificationSettings::isEnabledOrNull()` returns null, or when the readiness
check throws. An unreadable switch is not "off", so the banner does not hide.
The banner is `alert-danger` with this text: "**The verification switch or its
readiness could not be read.** The verification status is unknown. Check the
system log for details." The Verification System nav badge also shows.

## Admin Verification Email Send Tool (#1884)

**Location:** `app/admin/index.php?tab=verification` (Verification System tab)  
**Implementation:** `app/admin/index.php` (POST command handling) + `app/admin/includes/tab-verification.php` (UI rendering)  
**Access:** Admin only (`securePage()` + `hasPerm([2])`)  
**Independent of Feature Switch:** This manual admin tool runs regardless of
the switch (`VerificationSettings::isEnabledOrNull()`). A deliberate decision: the admin may want
to send a one-off batch of reminders even while the automatic system is paused
for operational reasons, or to test sending before enabling automation.

### Dashboard Layout (#1896)

`app/admin/includes/tab-verification.php` renders the tab as a dashboard. The
parts appear in this order, from top to bottom:

1. **Summary cards.** Seven cards: Eligible, Pending, Verified, Sold (count
   distinct cars), plus Bounced, Blocked, and Opted out (count distinct
   owners). `CarRepository::countVerificationSummary()` supplies the counts.
   Verified and Sold follow the queue Window control. The other five cards
   show the current state.
2. **System Status & Feature Switch panel.** The probes and the feature
   switch are described in [Admin UI](#admin-ui). The panel is a collapsible
   `<details>` element. It always renders directly above the Automatic Sending
   section, regardless of health. It is open when the system is not healthy
   (any state other than: switch on, Brevo ready, cron ready, unmatched-recipient
   count is 0, cron failure count is 0, no probe failed, and the reconciliation
   and suppression sync job states can be read). A job state that is
   `UNREADABLE` or `MISSING` makes the system unhealthy. A paused (`DISABLED`)
   job stays healthy, because an admin chose it. The automatic send job is not
   part of this rule. Otherwise the panel is collapsed.
3. **Automatic Sending panel.** Shows the job state, the last-run counts,
   the batch size, **Send Batch Now**, and Pause/Resume. A "Next eligible"
   line shows `last_run_at` plus `SendVerificationBatchJob::GUARD_INTERVAL_HOURS`
   (20 hours). The line shows the earliest time the job can run. The real
   send time is the first cron heartbeat after that time. **Send Batch Now**
   is a link to the Next Queue view (`status=next_queue`). It does not send.
   The send happens only when the admin presses **Send batch** in that view.
   If the batch size is unreadable (a failed query or a missing `id = 1`
   row), the Batch size row shows a `text-bg-danger` "Unavailable" badge and
   no Save form for every viewer. The form would post a placeholder value
   over the real setting. The tab never shows a default batch size.
   The job does not send while the batch size or the switch is unreadable.
   It logs the reason under `CronJobFailure` and pings `/fail` from `run()`.
   See [Preview & Send Flow](#preview--send-flow) for the admin send.
4. **Verification Queue.** One table with nine filter pills and the Window
   and Show controls. See [Verification Queue](#verification-queue).
5. **Recent Activity.** The latest 20 `cars_hist` rows with operation
   `VERIFIED` or `VERIFIED SOLD` (`CarRepository::findRecentVerificationActivity()`).
   The panel is a sortable table. It uses the vendored DataTables library.
   The newest row comes first by default. Click a column header to sort by
   that column. The table has no paging and no search. It has these columns:

   - **Time.** The time of the event.
   - **Operation.** `VERIFIED` or `VERIFIED SOLD`.
   - **Car.** The car. It links to `app/owner/cars/details.php?car_id=<id>`.
   - **Owner.** The owner name. It links to the Owner Management tab,
     `app/admin/index.php?tab=owner-mgmt&owner_id=<id>`.
   - **User ID.** The owner's user id. It links to
     `users/admin.php?view=user&id=<id>`.

   The owner in the Owner and User ID columns is the owner at the time of the
   event, from the history row. It is not the current owner. Each link opens in
   a new tab, as the Verification Queue links do. When the window has no events,
   the panel shows an empty-state message, not an empty table. The panel has its
   own Window control, in the `activity_window` URL parameter. This query reads
   `cars_hist` only, with no join to `cars`, so it can list a row for a car
   that has since been deleted (there is no foreign key from `cars_hist` to
   `cars`; see [DATABASE.md](DATABASE.md#no-enforced-foreign-key-constraints)).
   The Verified and Sold summary cards count differently: their query joins
   to `cars`, so a deleted car's history row does not count there. The two
   can disagree by the number of deleted cars with verification history.

Each part has its own fault domain. If one query fails, that part shows an
error or "unavailable" and the other parts still render.

#### Verification Queue

The queue replaces the earlier separate tables. One table shows all views.

**Filter pills, in this order:** `Eligible`, `Next Queue`, `Pending`,
`Bounced`, `Blocked`, `Opted out`, `Verified`, `Sold`, `Invalid email`.
Each pill is a plain GET link and shows its count. The allowed values are in
`CarRepository::QUEUE_STATUSES`. The default view is Eligible. An unknown
`?status=` value, for example the removed `all`, shows Eligible.

**Send order.** The batch sends cars by `last_verified ASC` (NULL first), then
`cars.id ASC`. The id tiebreak makes the order the same on every query.
Eligible lists eligible cars in this order, up to the Show limit. Next Queue
shows the first rows of Eligible, up to the batch size. A batch sends the same
cars that Next Queue shows.

**Next Queue count.** The pill shows `min(eligible, batch size)`. It shows no
count when the batch size or the summary cannot be read.

**What `Invalid email` counts.** `Invalid email` counts the unsold cars of a
live owner (not `noowner`) who have no `profiles` row, or whose address is
not NULL, not empty, and not well formed (#2594, #2599). A car counts once.
This pill can overlap the other pills. A car in `Invalid email` can also be
in another pill, for example Pending or Blocked. The view has no summary card.

**Where the pills read their state.** The owner's `profiles` row is the
system of record (#2101). Bounced counts cars whose owner has
`email_bounced = 1` for the owner's current address. Blocked counts cars whose
owner has `email_blocked = 1` for the owner's current address.
Opted out counts cars whose owner has `email_opted_out = 1`. An owner with no
`profiles` row gets no verification email, so the car is never Eligible.
The rule lives once, in `CarRepository::countVerificationSummary()`.

**Table columns:** Car, Chassis, Owner, User ID, Sent, Days, Status, Actions.
The Car cell links to the car details page (`app/owner/cars/details.php?car_id=N`).
The Owner cell links to the Owner Management tab
(`app/admin/index.php?tab=owner-mgmt&owner_id=N`). A row with no owner user
shows the owner name as plain text. Both links open in a new tab.
The User ID links to the user's admin page (`users/admin.php?view=user&id=N`)
in a new tab. A row with no owner shows a dash.

**URL state:** `?tab=verification&status=&window=&show=`. A view has its own
bookmarkable URL. `app/admin/index.php` checks each value against a fixed
allow-list. A value that is not in the list falls back to the default. It
never reaches SQL.

| Parameter | Allowed values | Default |
| --- | --- | --- |
| `status` | `eligible`, `next_queue`, `pending`, `bounced`, `blocked`, `opted_out`, `verified`, `sold`, `invalid_email` | `eligible` |
| `window` | `7`, `30`, `90`, `365` (days), `0` (all time) | `30` |
| `show` | `10`, `25`, `50`, `100` (rows) | `25` |

The page also reads `activity_window` for Recent Activity. It uses the same
allowed values and the same default as `window`.

Rules for the controls:

- **Window** applies to the Verified and Sold views and their summary cards
  only. The other views show the current state.
- **Show** limits the number of rows. Show applies to every view except Next
  Queue, which previews one batch (see
  [Preview & Send Flow](#preview--send-flow)).
- The Pending view lists the longest-waiting car first.
- The Verified and Sold views count each car one time. The pill count and
  the list length match **only when the pill count is at or below the
  current Show limit.** A pill count above the limit is still correct; the
  list is only the top rows the limit allows.

**Pending definition.** A car is Pending when all of these hold, per
`CarRepository`'s `verificationPendingWhereSql()`:

- It has a live verification link: `vericode` is set, and `vericode_sent_at`
  is within `CarVerificationEmailComposer::LINK_TTL_DAYS` (60 days) of now.
- The owner has not responded: `last_verified` is null or earlier than the
  send, and `solddate` is null.
- The owner's profile has no flag (`email_bounced`, `email_blocked`,
  `email_opted_out`). A car whose owner has a flag shows under its own pill
  instead. A car whose owner has no `profiles` row can still be Pending.

**Status chip.** The Status column shows the owner's profile flags first, then
the car's latest email event. `VerificationTabStatus::chip()` builds the chip,
and `CarRepository::findLatestEmailEventPerCarWithPrecedence()` selects the
event. The chip uses this order: no profile, invalid email, blocked, bounced, opted out, then
the latest event. For the flags (blocked, bounced, opted out), the batch
report (`SendPolicy::verificationReason()`) and the account
notice (`EmailNoticeBuilder`) use the same order, so the three views give one
reason for an owner with more than one flag (#2461). "Invalid email" is in
the chip only. The eligibility query keeps such a car out of the batch, so
the batch report never gives it as a reason (#2594). The
possible chips, not in priority order, are: No profile, Invalid email, Blocked, Opted out, Sent, Delivered, Soft bounce (with
reason), Bounced, Spam complaint, and Unknown event names.
"Bounced" covers `EmailEventApplier::HARD_BOUNCE_EVENTS` (`hard_bounce`,
`blocked`, `invalid`, `invalid_email`). The Brevo event `invalid_email` still
shows "Bounced". The "Invalid email" chip comes from the owner's address, not
from an event. Its kind is `bad_address`. "Delivered" covers four Brevo event
names: `delivered`, `unique_opened`, `opened`, and `click` — an open or a
click proves the message arrived, so each renders the same chip as a plain
delivery. "Spam complaint" renders for the `spam` event. The reason text on
soft-bounce and other chips is Brevo free text. The page escapes it with
`htmlspecialchars()` at render time.

A Brevo event name this system does not otherwise recognize renders its own
chip: the literal event name, with underscores turned to spaces and the
first letter capitalized (for example `deferred` renders as "Deferred"),
styled as a plain, low-emphasis chip. This keeps a new or unlisted Brevo
event visible instead of showing nothing. The logic is in `VerificationTabStatus::chip()`'s
`default` case. `invalid_email` is excluded from this example because it is
one of the hard-bounce events above, and so always renders "Bounced"
instead of reaching this `default` case.

**Chip precedence rule.** A terminal event always outranks a later
"Delivered" event in the same send cycle. Terminal events are
`EmailEventApplier::HARD_BOUNCE_EVENTS` (hard bounce, blocked, invalid,
invalid email) plus `EmailEventApplier::SUPPRESSION_EVENTS` (spam,
unsubscribed). For example, Brevo can report a message as delivered and then
hard bounce it. The chip shows Bounced. Rules that select the chip event:

1. The current send cycle starts at the car's latest `sent` event. The cycle
   holds that event and all later events with the same `car_id` or the same
   `brevo_message_id` as that `sent` event. Other events for the owner's
   other cars never count. Another later event with `car_id` NULL counts only
   when it is a hard bounce or a suppression event.
   A car with no `sent` event uses only the events with its own `car_id`.
2. In the cycle, a terminal event wins over any other event, at any time.
3. If no terminal event exists, the latest event wins (`occurred_at DESC`,
   then `id DESC`).

The send cycle is set by time, not only by `brevo_message_id`. A `sent` row
has a `local:` ID when the mailer gave no Brevo message ID. A webhook event
always carries Brevo's own ID. The two IDs never match, and the chip does not
need them to. The message ID match only adds rows that carry another car's
`car_id` (see "What the dashboard chip shows" below). This differs from the original FRD text. The project owner approved
the difference.

The project owner also approved `unsubscribed` as a terminal event. The FRD
list did not include it.

**Profile states in the chip.** The owner's profile state comes before the
latest event, because it stops all verification email to the owner. The
checks run in this order, and the first match wins (`VerificationTabStatus::chip()`):

1. The owner has no `profiles` row: "No profile". The row has no action button.
2. The owner's address is not NULL, not empty, and not well formed. The car
   is not sold, and the owner is a live user who is not `noowner`. The chip
   shows "Invalid email". The row has no action button. Its title says: "This
   owner's email address is not valid. Fix the address on the owner's
   account." The check uses the same pattern as `findVerificationEligible()`
   in CLASSES.md (#2594).
3. `email_blocked = 1`: "Blocked". The reason text is the readable form of
   `email_blocked_cause`: `spam` gives "Spam complaint", `unsubscribed` gives
   "Unsubscribed in Brevo", `blocklist` gives "On Brevo blocklist", and NULL
   or an empty value gives "Cause unknown". A cause that has no label shows as stored (#2458).
   The reason shows as small muted text under the badge.
4. `email_bounced = 1`: "Bounced". The reason text is the reason of the
   latest event when that event is a hard bounce, else empty.
5. `email_opted_out = 1`: "Opted out".
6. Otherwise the chip shows the latest email event, as the rules above select it.
   A hard-bounce event shows "Bounced" also for an owner with no bounce flag.
   A legacy `request` or `requests` row shows "Sent". The webhook and the
   reconciliation job do not record these events now (#2458).

The tab does not read suppression events or `cars_hist` to find the cause.
The cause is the stored `email_blocked_cause`. Steps 3 and 4 count a flag only
when it applies to the owner's current address (#2356). The tab reads the
`email_blocked_active` and `email_bounced_active` columns for this.

The bounce flag comes before the opt-out, and a hard-bounce event comes after
it (#2461). An opted-out owner gets no new sends, so the latest event can be
a hard bounce at an address the owner no longer uses. That old event does not
hide the opt-out.

**Why the filter pill and the status chip can disagree.** The pill is based
on the car's current state. The chip is based on the latest email event.
These two sources do not always match. For example, a car with one soft
bounce:

- The chip shows **Soft bounce**.
- The car is still under the **Pending** pill. A soft bounce is not final.
  The registry escalates repeated soft bounces, except for owner contact mail. The
  owner's `email_bounced` flag stays 0, and the Pending view includes only cars
  whose owner has no flag.

The car moves to the **Bounced** pill only when the owner's `email_bounced`
flag becomes 1. This is not a fault. Use the pill to find the car. Use the chip
to see what happened to the last email.

A second case: mail that is not a verification send. A hard bounce on a
password-reset email sets the owner's `email_bounced` flag. The event row has
`car_id` NULL, and the chip of each car of the owner shows **Bounced**. A
`delivered` event for the same password-reset email has `car_id` NULL too, and
it does not change any chip. The chip of a car shows a `car_id` NULL row only
when the event is a hard bounce or a suppression event. See
[Event Recording and the Car Chip](#event-recording-and-the-car-chip).

A third case: after an admin clicks **Clear Bounced**, the car's Status
chip can still show **Bounced**. Clear Bounced clears `profiles.email_bounced`
and writes a `logs` audit row. It does not change or delete the car's
`er_email_events` rows. The hard-bounce event stays the latest terminal
event in the car's open send cycle, so the chip keeps showing Bounced until
a new verification email starts a new send cycle. The pill and the action
button react at once: the car leaves the Bounced pill, and its row offers
**Mark Bounced** again, because both read the profile `email_bounced` flag, not the
event history.

**Contextual action per row.** Each row has one action button. It replaces
the three buttons per row in the earlier tool. The owner's state selects the
button, in this order:

| Owner state | Button | POST `command` |
| --- | --- | --- |
| Blocked (`email_blocked` applies to the owner's current address) | Clear Block | `clear_block` |
| Opted out (`email_opted_out` is set) | Clear Opt-out | `clear_opt_out` |
| Bounced (`email_bounced` applies to the owner's current address) | Clear Bounced | `clear_bounced` |
| None of these | Mark Bounced | `mark_bounced` |

This is a clear order, not the Status chip order. An owner who is bounced and
opted out shows the "Bounced" chip and the Clear Opt-out button.

An owner with several flags shows the first action that applies. After the
admin clears one flag, the row shows the next action. For example, after Clear
Block on a blocked and bounced owner, the row shows Clear Bounced. When the
chip reads Soft bounce, the Mark Bounced button is disabled. One soft bounce
does not confirm a dead address.

Clear Block and Clear Opt-out undo a choice or a complaint of the owner, so
they need a confirm step. Their buttons open a modal with the text "Confirm
that the owner asked for this change." The Confirm button adds `command` and
`owner_requested=1` to the row's form and submits it
(`app/admin/assets/js/tab-verification.js`). Mark Bounced and Clear Bounced
submit at once.

The handlers and their owner-level effects are described in
[Mark Bounced / Clear Bounced / Clear Block / Clear Opt-out](#mark-bounced--clear-bounced--clear-block--clear-opt-out-owner-level-actions).

Each button submits a sibling form through the `form=` attribute, because the
Next Queue view wraps its table in the batch form and nested forms are not
valid HTML. Editors see a dash in the Actions column (read-only). A row
whose owner could not be loaded, has no `profiles` row, or is the `noowner`
system account (the GDPR-erasure reassignment target), also shows a dash: the
four actions all act on the whole owner, and `noowner` can hold many unrelated
cars. The server independently rejects any of the four commands posted for a
`noowner`-owned car.

### Preview & Send Flow

**GET request (no side effects):** The Next Queue view of the Verification
Queue (`?tab=verification&status=next_queue`) renders a table of eligible cars,
up to the configured batch size (`VerificationSettings::batchSizeOrNull()`),
under the heading "Send Verification Emails". If the batch size is unreadable,
the preview lists no cars and shows an error instead. Car data shown: ID, chassis,
owner name, sent date, days, status chip, and the row action. Every dynamic
value is HTML-escaped at render time.

**POST `verification_send_batch` action:** Sends verification emails to one batch of cars.
CSRF token validated first (`Token::check()`); missing/invalid token includes the
standard UserSpice token-error page and no writes occur. The handler then reads
`batchSizeOrNull()`. On `null`, it adds an error that names the
`VerificationConfigWarning` log, sends no email, and shows the error on the
page with no batch results.
The admin send does not read the switch. Then, for each submitted car ID:

1. Look up the car row (`findById()`)
2. Re-evaluate eligibility via `VerificationEligibility::skipReason()` — a car
   can change state between GET and POST (sold, bounced, suppressed, verified
   by owner), and is reported as skipped with the reason rather than sent or
   dropped
3. Cars passing the re-check are sent via `CarVerificationSendService::sendOne()`,
   orchestrated per-batch by `VerificationBatchSender::processBatch()`
4. Result is rendered in the response as a plain HTML report card: four
   sections (Sent N / Unrecorded N with reasons / Skipped N with reasons /
   Failed N with reasons). Unrecorded covers a send that genuinely went out
   but whose follow-up bookkeeping failed (`SendResult::sentUnrecorded()`) —
   distinct from a clean send so the admin isn't shown a false all-clear. No
   PRG pattern — refresh risks double-posting, accepted as within the admin
   tool's manual, low-frequency, single-operator trust model. No silent
   totals (AC13): every car gets a per-row outcome line.

### Mark Bounced / Clear Bounced / Clear Block / Clear Opt-out (Owner-level Actions)

**Critical semantics:** These actions are owner-level, not car-level. Each
one writes the owner's one `profiles` row. Nothing is written to `cars`, and no
action fans out to cars (#2101). The queue shows one of the four buttons for
each car row. See [Verification Queue](#verification-queue).

Mark Bounced, Clear Bounced and Clear Opt-out each run in one transaction that
the handler opens. Each one locks the `profiles` row and the `users` row
(`SELECT ... FOR UPDATE OF p, u`) before it writes. Clear Block runs its own
transaction (see below). An owner with no `profiles` row gets an error and
nothing is written. Each flag change writes one `logs` row (see
[Flag-change audit rows](#flag-change-audit-rows)).

**Mark Bounced** (`mark_bounced` POST):

- Records the owner's **current `users.email`** (not the car's denormalized
  `cars.email`) in `profiles.email_bounced_address`, with `email_bounced = 1`
  and `email_bounced_at` set to now, via
  `CarVerificationManager::setBouncedForOwner()`. The address is stored in
  lower case.
- A repeat on the same address changes nothing. A bounce on another address
  is rewritten with the new address and time.
- **Never reassigns car ownership** — a defect in the original, deleted tool that
  this rebuild fixes. All cars remain owned by their original owner.
- Writes one `logs` row with source `admin`. The flash message says "marked as
  bounced" when the flag changed and "already marked as bounced" when it did not.

**Clear Bounced** (`clear_bounced` POST):

- Clears `profiles.email_bounced`, `email_bounced_address` and
  `email_bounced_at` via `CarVerificationManager::clearBouncedForOwner()`
- Sets `email_bounce_cleared_at` to now. Soft bounces before this time do not
  count toward a new escalation, so one new soft bounce after a clear does not
  escalate.
- Idempotent: calling it twice on the same owner has no effect the second time
- Writes one `logs` row with source `admin`

**Confirm step.** Clear Block and Clear Opt-out undo a choice or a complaint
of the owner. The admin confirms that the owner asked for the change. The
confirm modal posts `owner_requested=1`. The handler checks the field after
the permission check. A POST without `owner_requested=1` changes nothing,
makes no Brevo call, and shows "Confirm that the owner asked for this change."
So a missing modal fails closed. Each log row of these two actions records
`owner_requested` and the acting admin ID.

**Clear Block** (`clear_block` POST):

- Removes the block at Brevo and in the registry, via
  `CarVerificationManager::clearBlockedForOwner()`. Without the Brevo call,
  Brevo keeps the address on its blocklist. Brevo then still drops the mail,
  and the next full suppression backfill sets `email_blocked` again.
- Clears `email_blocked`, `email_blocked_address`, `email_blocked_at` and
  `email_blocked_cause`. It does not change `email_opted_out` or
  `email_bounced`.
- The method runs these steps:
  1. Read the profile with no lock. When `email_blocked` is 0, make no Brevo
     call and write nothing. The admin sees "no block to clear."
  2. Pick the address to unblock: `email_blocked_address`, or the owner's
     `users.email` when that is NULL or empty.
  3. Apply the [address rules](#clear-block-address-rules). Only an address
     that passes all of them goes to Brevo.
  4. Record the clear time, then call Brevo (`DELETE`, see below). When the
     call fails, write nothing. The flag stays set. A case with no Brevo call
     records the clear time at the start of step 5.
  5. Begin a transaction. Lock the `profiles` row and the `users` row. Clear
     the flag only when `email_blocked_address` is the same value as in step
     1. Brevo is called before the lock, so a slow Brevo answer holds no row
     lock.
  6. Write the audit row with `cleared_at` (the time from step 4) and
     `owner_requested`. Commit. When the `logs` insert fails, roll back. The
     flag stays set.
- When the stored address changed during the Brevo call, the method rolls back
  and writes nothing. Brevo may already have removed the block for the old
  address. The admin sees "The block changed during this action. The registry
  flag did not change. Try again."
- When another request cleared the flag during the Brevo call, the method
  commits with no audit row. The admin sees "no block to clear."
- After a clear, when `email_bounced` still applies to the owner's current
  address and `email_opted_out` is 0 (both read under the lock), the admin
  also sees "This owner is also marked bounced. Use Clear Bounced if the
  owner's mailbox works." The row then shows Clear Bounced. When the owner is
  also opted out, the row shows Clear Opt-out next, so the message does not
  show.

#### Clear Block address rules

| Case | Brevo call | Registry flag | Admin sees |
| --- | --- | --- | --- |
| Address to unblock is empty (no `email_blocked_address` and no `users.email`) | No | Cleared | "... cleared of the block in the registry. No address is on record, so Brevo was not called." |
| Address is not the owner's current `users.email` under `EmailAddress::normalize()` | No | Cleared | "... cleared of the block in the registry. The blocked address is no longer this owner's address. The Brevo block stays." |
| Another user has the address as `users.email` (`CarRepository::findUserIdsByAddress()`) | No | Cleared | "... cleared of the block in the registry. Another account uses this address. The Brevo block stays." |
| Address is the owner's current `users.email` and no other user has it | Yes | Cleared on 2xx or 404 | "... cleared of the block. Brevo no longer blocks this address." |
| Same as above, and the Brevo call fails (not 404) | Yes | Not changed | "Brevo did not remove the block. Try again later." |
| Same as above, and Brevo is not set up (no API key). A failed query on the key also gives the text of the row above, with no call made | No | Not changed | "Brevo is not set up on this site, so the block was not removed. The registry flag did not change." |
| Same as above, and a key is set but the SDK is missing or does not load | No | Not changed | "Brevo did not remove the block because of a fault in the Brevo plugin. The registry flag did not change. Check the logs." |

The owner label replaces the "..." in the table. The rules
keep the action from removing a Brevo block that belongs to another person.
A different user may now hold the old address.

**The Brevo call.** `BrevoBlocklistClient::unblock()` sends
`DELETE /v3/smtp/blockedContacts/{email}` through the Brevo SDK method
`smtpBlockedContactsEmailDelete()`.

- A 2xx answer means Brevo removed the address. A 404 (`document_not_found`)
  means that the address was not blocked. Both count as success.
- Pass the raw address to the SDK. The SDK encodes the path value once. An
  address that the code encodes first reaches Brevo encoded twice. Brevo
  looks up the wrong address and answers 404, so the registry flag clears and
  the Brevo block stays.
- The call logs nothing and keeps no exception message. The SDK puts the
  request URL, with the address, in its messages, and a Brevo error body can
  repeat the address. On failure, the manager logs the owner ID, the reason,
  the HTTP status and a log-safe detail only: `Verification: Clear Block
  Brevo unblock failed for owner %d (reason %s, HTTP %s, detail %s)`. The
  detail is an `ExceptionLogSummary`, or a `BrevoApiFactory` cause code
  (followed by `: <ExceptionLogSummary>` when the SDK autoloader threw).
- On success, the manager logs `Verification: Clear Block Brevo unblock done
  for owner %d (outcome %s)` at once, before the registry write. If that
  write then fails, the log still shows that Brevo removed the block. Run
  Clear Block again: Brevo answers 404, and the registry flag clears.
- In local development, `BrevoDevOverride` points the call at mock-brevo
  (`BREVO_API_HOST`).

**Clear Opt-out** (`clear_opt_out` POST):

- Clears `profiles.email_opted_out` and `email_opted_out_at` via
  `CarVerificationManager::clearOptedOutForOwner()`. It changes nothing else
  and makes no Brevo call. The block and the bounce stay.
- The flash message says "cleared of the opt-out" when the flag changed and
  "no opt-out to clear" when it did not.
- Writes one `logs` row with source `admin` and `owner_requested`.

No `logs` row that Clear Block or Clear Opt-out writes holds an email address
or an exception message. A `catch` block logs the `ExceptionLogSummary` only.

All four actions are POST-only, check the CSRF token first, and need the
`admin` role. An editor's attempt is refused and logged. On both success and
error, the result is converted to a UserSpice session flash message
(`usError()`/`usSuccess()`) and the page renders normally (standard
POST-then-render pattern, no redirect). On success, the flash message names the
owner. The command `clear_suppression` no longer exists. A cached old form
that posts it, or any other unknown command, changes nothing. The admin sees
"That action is no longer available. Reload the page and try again.", and an
`ElanRegistry` log row names the command.

#### Flag-change audit rows

`profiles` has no history table. The `cars_hist` operations `EMAIL SUPPRESSED`,
`EMAIL BOUNCED`, `EMAIL BOUNCE CLEARED`, `EMAIL SUPPRESSION CLEARED` and
`SUPPRESSION CLEARED BY OWNER` are no longer written. Old rows remain. The audit
trail for a flag change is one `logs` row, which
`DeliverabilityFlagLog::record()` writes (see [CLASSES.md](CLASSES.md)). The row
has:

- `logtype`: `LogCategories::LOG_CATEGORY_EMAIL_BOUNCED`
- `user_id`: the acting user, or 0 for a delivery event, a cron job or an import
- `logs.metadata` JSON: `owner_id` (integer), `flag` (`email_opted_out`,
  `email_blocked` or `email_bounced`), `old`, `new` and `source`
- Two optional `logs.metadata` keys, present only when the caller sets them:
  `cleared_at` (string, `Y-m-d H:i:s`) and `owner_requested` (integer 1).
  Clear Block and Clear Opt-out set `owner_requested`. Clear Block also sets
  `cleared_at`. It is the time that Clear Block recorded before its Brevo
  call, or at the start of its transaction when it made no Brevo call. The readers use `cleared_at` in place of `logdate`
  (`CarRepository::latestFlagClearAt()`). The reason is that the row is written
  after the Brevo call, and an import entry dated between the two times is a
  new block.
- `lognote`: the same values as text

`source` is one of `owner`, `admin`, `webhook`, `reconciliation`, `import` or
`email_change`. The row never holds an email address. `record()` writes nothing
when `old` equals `new`. Clearing the UserSpice logs (admin Logs page) removes
this trail. It also removes the Clear Block times, so the
[suppression import](#brevo-suppression-list-import-1923) then has no lower
bound for `email_blocked`.

### Resume Registry Email (Owner Self-Service)

The Account Settings page shows a section (anchor id `resume-emails`) when
the owner's profile has `email_opted_out = 1` or `email_blocked = 1`. Both flags
pause verification email for every car the owner has, including a car added
after the flag was set. The opt-out also stops all other registry email except
account mail. See [Send Policy](#send-policy-2360).

- `email_opted_out`: the owner chose to stop email. The Resume button clears it.
- `email_blocked`: Brevo flagged the address (spam complaint, unsubscribe or
  blocklist). The Resume button cannot clear it. An admin clears it, and a
  confirmed change to another address clears it. Below the button, the section
  says "Change your email address or contact an admin." With only
  `email_blocked` set, the button is not shown.

The section displays "Registry email is paused for you. This includes
verification email for {N} of your cars." N is the count of the owner's cars.
When the owner did not opt out (`email_blocked` only), the first sentence is
"Some registry email is paused for you." instead, because a block alone does
not stop a message from an admin. The `findVerificationEligible()` query excludes a
car when any of the three flags is 1, or when the owner has no `profiles` row.

The button POSTs with CSRF. The handler clears `profiles.email_opted_out` and
`email_opted_out_at` in one transaction, via
`CarVerificationManager::clearSuppressedForOwnerByOwner()`. It writes one `logs`
row with source `owner`. It writes nothing to `cars` and does not touch
`email_blocked` or `email_bounced`. Resumed cars go back into the normal cron
schedule. There is no immediate send.

The owner can clear only an opt-out. The block and the bounce stay, so
verification still excludes an owner who has either flag. The result messages are:

- The owner has no block and no bounce: a success message.
- The opt-out changed, and the owner has a block: a warning (`usWarning()`)
  that says the opt-out is removed, emails stay paused because the provider
  flagged the address, and "Change your email address or contact an admin."
- The opt-out did not change, and the owner has a block: an error that gives
  the same reason and next step.
- The owner has a bounce and no block: the same two messages, with the reason
  "email to your address bounced" and the next step "Update your email address".

A block wins over a bounce.
`usWarning()` queues a UserSpice generic message, which the page shows as the
neutral (dark) toast.

The manager locks the profile row, so a double-submit is safe: the second
request waits for the first to commit, reads 0, and succeeds. If the clear or
its audit row fails, the page rolls back both, and the owner sees "Nothing was
changed".

### Email-Paused Notice on the Account Page (#1899, #2356)

The account page (`usersc/account.php`) shows one notice when email to the owner is blocked,
bounced or opted out. The notice is about the owner, not about a car. An owner
with no car sees it too (#2319). It links to the fix, so the owner does not
need to know where to look.

**Builder:** `EmailNoticeBuilder::buildForOwner(int $ownerId): ?array`
(`usersc/classes/Car/EmailNoticeBuilder.php`). It calls
`CarRepository::effectiveEmailFlags()` for every owner. A flag for an old
address does not show (see [Address-Match Rule](#address-match-rule-2356)).
For a block with an address, it also calls
`CarRepository::ownerBlockEventCauses()` and `CarRepository::latestBlockClearAt()`.
It returns `null` when no flag applies. The array holds `kind`, `address`,
`date`, `causes`, `alsoOptedOut`, `optedOutDate` and `contentHash`.

**States.** One state shows. The builder picks it in this order:

| State | `kind` | When | Address and date |
| --- | --- | --- | --- |
| Blocked | `blocked` | `email_blocked` applies | `email_blocked_address`, `email_blocked_at` |
| Bounced | `bounced` | `email_bounced` applies and no block applies | `email_bounced_address`, `email_bounced_at` |
| Opted out | `opted_out` | `email_opted_out` is set and no block or bounce applies | no address, `email_opted_out_at` |

- A block wins over a bounce.
- With a block or a bounce, `alsoOptedOut` is true when the owner also opted out.
- If a block or bounce has no stored address, `address` is the owner's current
  `users.email`. That flag applies to the current address.
- A NULL `_at` column gives a null date. The notice then shows no date.
- `causes` is a list of block causes. Each value is `spam`, `unsubscribed` or
  `blocklist`, and each cause appears once. It is empty for a bounce, an
  opt-out, and a block with no known cause.
- The builder builds the list in this order:
  - The profile cause, `email_blocked_cause`, comes first.
  - Each other `spam` or `unsubscribed` event for the blocked address follows.
    The builder counts only events after the latest clear of the block. An
    admin Clear Block (source `admin`) and a confirmed email change (source
    `email_change`) both clear it. The later of the two times applies.
    Events follow the order of `CarRepository::BLOCKED_CAUSES`.
- An `adminBlocked` import row has the event `unsubscribed` and a message ID
  that starts with `suppression-import-blocklist-`. The repository gives the
  cause `blocklist` for that row, not `unsubscribed`. So a profile cause
  `spam` and a later admin block give `spam` and `blocklist` (#2500).
- A `blocklist` profile cause ignores `unsubscribed` events. An admin-block
  row from before #2500 has no tag, so the notice would otherwise say the
  owner unsubscribed. The import retags such a row when it sees the contact
  again (see [the import](#brevo-suppression-list-import-1923)). This rule stays for a
  row that the import does not see again, for example when the contact is no
  longer on Brevo's list.
- The hard-bounce event `blocked` is not a block cause.
- An unknown profile cause adds no profile cause. The builder writes a log
  line. Event causes still apply (#2318).
- With no address, the builder runs no event query. The list then holds only
  the profile cause.
- If the event lookup fails, the builder logs the failure with no exception
  message and keeps the notice with the profile cause only. The flags already
  show the block, so the owner still sees it.

**Copy.** The partial `app/views/_email_paused_notice.php` shows this text. It
never shows the word "Brevo". The cause texts are in
`EmailNoticeBuilder::CAUSE_TEXT`. The partial escapes them.

| State | Message |
| --- | --- |
| Blocked, cause `spam` | "Email to `<address>` is blocked because a message to this address was reported as spam." |
| Blocked, cause `unsubscribed` | "Email to `<address>` is blocked because this address unsubscribed from registry email." |
| Blocked, cause `blocklist` | "Email to `<address>` is blocked because an administrator blocked this address." |
| Blocked, two causes | "Email to `<address>` is blocked because `<A>` and `<B>`." `<A>` and `<B>` are cause texts from the rows above, in list order. |
| Blocked, three causes | "Email to `<address>` is blocked because `<A>`, `<B>` and `<C>`." The texts are in list order. |
| Blocked, no cause | "Email to `<address>` is blocked." |
| Bounced | "Email to `<address>` bounced on `<date>`." The text "on `<date>`" is absent when the date is null. |
| Opted out | "You opted out of registry email on `<date>`." The text "on `<date>`" is absent when the date is null. |

- The partial keeps the list order. One cause text stands alone. Two texts
  join with "and". Three texts join as "A, B and C". Three causes are rare.
  For example, a message was reported as spam (profile cause `spam`). Then an
  administrator blocked the address at Brevo, and the import wrote a tagged
  admin-block row. Then the owner unsubscribed, and the webhook wrote an
  `unsubscribed` row. The list is `spam`, `unsubscribed`, `blocklist`, in
  `CarRepository::BLOCKED_CAUSES` order: "Email to `<address>` is blocked
  because a message to this address was reported as spam, this address
  unsubscribed from registry email and an administrator blocked this address."
- Every notice line uses the warning style, `er-email-notice__line--problem`.
  The opted-out notice uses it too.
- A blocked or bounced notice adds "Change your email address or contact an
  admin." It has two links: **Change email** (`usersc/user_settings.php#account-email`)
  and **Contact an admin** (`app/owner/contact/index.php`).
- When `alsoOptedOut` is true, the notice adds "You also opted out of registry
  email." and the **Resume** link.
- The opted-out notice has the **Resume** link (`usersc/user_settings.php#resume-emails`).
- The partial shows the opt-out date only in the opted-out state. In a blocked
  or bounced notice, it shows no opt-out date.
- The partial escapes both addresses with `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`.

Dismissing the notice stores a key in `sessionStorage`. The key includes
`contentHash`. The notice stays hidden for that browser tab until the state
changes or the session ends.

### Send Policy (#2360)

**Class:** `SendPolicy` (`usersc/classes/Car/SendPolicy.php`)

`SendPolicy` is the one table that says which owner flags stop which mail.
The verification send, the owner-to-owner contact endpoint, the admin
contact endpoint, and `TransferEmailService` all ask it before they call
`email()`. The endpoint files are `app/api/contact/send-owner-email.php` and
`app/admin/includes/process-admin-contact.php`.

| Mail | Blocked by | Who is told |
| --- | --- | --- |
| Verification email | No profile, `email_bounced`, `email_opted_out`, `email_blocked` | The admin batch report shows the reason for each refused car |
| Owner-to-owner contact | No profile, `email_bounced`, `email_opted_out`, `email_blocked` | Nobody. The sender gets the same response as for a real send, to stop address enumeration. A log line names the user IDs and the flag names |
| Admin contact | No profile, `email_bounced`, `email_opted_out`. Not `email_blocked` | The admin or editor sees a message. It gives the bounce date, the opt-out, or the missing profile |
| Transfer notices (`TransferEmailService`: request notice, response to the requester, decision notice to the previous owner) | No profile, `email_bounced`, `email_opted_out`, `email_blocked` | Nobody. The service logs the skip in the `EMAIL_ERROR` category. The log line names the user ID and the flag names. `sendRequest()` returns `TransferNoticeOutcome::Skipped`. The caller logs the skip, and the admin alert says that the current owner got no notice. `sendResponse()` counts a skip as not sent. When no notice was sent, the caller logs "No transfer ... notification sent" |
| Account mail (join, password reset, email change, passwordless, reauthentication) | Never blocked | Not applicable |
| Registrar feedback | Never blocked | Not applicable |

- An admin can write to an owner whose only flag is `email_blocked`. An
  admin block stops registry mail. It does not stop a direct message from
  an admin.
- The transfer admin alert goes to admin addresses. The policy does not
  apply to it.
- A bounce stops all four kinds, because the address does not accept mail.
- Opt-out now covers all non-account mail. Before #2360, it covered only
  verification email.
- Flags follow the [Address-Match Rule](#address-match-rule-2356).
  `email_opted_out` applies whatever the address. `email_blocked` and
  `email_bounced` apply while their stored address matches the current
  `users.email`. A NULL stored address counts as a match.
- When an admin names an address that more than one user holds, one blocking
  flag on any of those users stops the message.
- When an admin names an address that no user holds now, the message is not
  sent. The admin sees "No owner has this address now."
- Contact logs hold user IDs and flag names. They never hold an email
  address.

### The Shared Send Service

**Class:** `CarVerificationSendService` (`usersc/classes/Car/CarVerificationSendService.php`)

The eligibility query, vericode rotation, email composition, and send sequence
are NOT duplicated between the admin tool and the cron job. Instead, both
callers use `CarVerificationSendService`, a stateless service whose public
methods are pure functions of their arguments + current DB state. No
`$_POST`/`$_SERVER`/session lookups live here — anything specific to the admin
environment belongs in `app/admin/index.php` (the Verification tab's POST command handling).

**Key Methods:**

- `findEligible(int $limit, int $offset): array` — delegates to
  `CarRepository::findVerificationEligible()` verbatim; the single query both
  callers use
- `sendOne(object $carData): SendResult` — send one car's email, return sent/failed.
  It mails the owner's `users.email`. `cars.email` is only a copy, and the
  send does not read it. An empty `users.email` fails the send ("Owner has
  no email address."). It writes the mailed address to the `sent` event row
  and to `$carData->email`, so the admin report shows the real recipient.
  It passes `['tags' => AppConstants::VERIFICATION_EMAIL_TAG]` to `email()`.
  It stores Brevo's message ID on the `sent` row (see
  [Message ID of the `sent` Row](#message-id-of-the-sent-row)).
  It does not send when `VerificationSettings::brevoReady()` is false. It
  returns a failed `SendResult`, and the vericode stays unrotated.

**Intended Reuse by #1885:** The cron job that follows this issue will call
`sendOne()` in the same sequence, with the same eligibility rules. This prevents
the admin preview and cron from disagreeing about which cars are due.

### Message ID of the `sent` Row

The webhook matches an event to a `sent` row by message ID. So the `sent` row
must carry the real Brevo message ID (#2359). `CarVerificationSendService`
reads `sendinblueLastMessageId()` before and after `email()`. The plugin
resets this value to null at the start of each `sendinblue()` call. The service
still compares the two reads, because a stale value must never pass for the ID
of this send.

| Condition after `email()` returns `true` | Value of `er_email_events.brevo_message_id` |
| --- | --- |
| The value is not empty and differs from the earlier read | The real Brevo message ID |
| The value is empty, or equals the earlier read | `'local:' . hash('sha256', $newVericode)`. The send logs a warning (`LOG_CATEGORY_EMAIL_ERROR`). |

The `local:` fallback gives every row a distinct key in the
`UNIQUE(user_id, brevo_message_id, event)` index (no NULL collision). Two sends
with no Brevo ID make two `sent` rows. A webhook event never carries a
`local:` ID, so step (a) of the matcher cannot match a `local:` row. An event
for that send can still match by step (b), through the plugin's own message
row. The row stores a hash of the code, never the code.

### Brevo Webhook Receiver (#1887)

**Location:** `app/api/webhooks/brevo.php`
**Not in `$path`, no `securePage()`:** Brevo is an external caller with no
UserSpice session. Authentication is a static bearer token instead (below).
**Method:** POST only; anything else gets a 405, matching every other
`app/api/` endpoint's convention.

**Auth:** `Authorization: Bearer <token>`, compared with `hash_equals()`
against `$_ENV['BREVO_WEBHOOK_TOKEN']` — reads `$_ENV`, not `getenv()`, since
`Dotenv::createImmutable()` (`users/init.php`) never calls `putenv()`, so
`getenv()` would always return `false` here even with a correctly configured
`.env`. Fails **closed**: an empty/missing configured token rejects every
request rather than accepting everything.
Rejections are logged under `LOG_CATEGORY_SECURITY` with only a short hashed
prefix of the provided token, never the raw value. See
[ENVIRONMENT.md](ENVIRONMENT.md) for how to generate and set this token, and
[RELEASE_NOTES_TEMPLATE.md](RELEASE_NOTES_TEMPLATE.md)-driven release notes
for the per-environment setup step.

**Rate limiting:** Two IP-scoped keys (see `usersc/includes/rate_limits.php`):

- `brevo_webhook` — checked only **after** auth passes; gates the entire
  request via 429 if the limit is exceeded. A rate-limiter failure (which
  fails open, matching `app/api/shared/join-failure-report.php`'s pattern)
  can only ever become a throughput bypass, never an auth bypass.
- `brevo_webhook_auth_failure` — checked **during** the auth-failure branch
  itself in `brevo.php`; gates only whether that failure gets logged (the
  401 response is never affected by rate-limit state). Prevents a spammed
  invalid-token attack from unboundedly growing the `logs` table while
  preserving the security invariant above.

**Gates, in order:** method, auth, rate limit, Brevo prerequisites. The
verification switch is not a gate. The webhook records events of all registry
mail while the switch is off (#2359). If `brevoNotReadyReason()` returns a
reason, the webhook returns 2xx and logs the reason once under
`LOG_CATEGORY_VERIFICATION_CONFIG_WARNING`. To stop the webhook in an incident,
see [Stop Event Writes in an Incident](#stop-event-writes-in-an-incident).

**Processing steps** (`BrevoWebhookEventProcessor::process()`):

1. **Shape check.** The payload must be a JSON object. It must have the string
   fields `email`, `event` and `message-id`, and none may be empty. A message ID
   longer than 255 bytes is also malformed. These cases return `MALFORMED`.
2. **Event filter.** The processor accepts only the eight events in
   `BrevoWebhookEventProcessor::DELIVERY_EVENTS`: `delivered`, `soft_bounce`,
   `hard_bounce`, `blocked`, `invalid`, `invalid_email`, `spam` and
   `unsubscribed`. Any other event (for example `opened` or `click`) returns
   `IGNORED`. It writes no row. It logs the event name only, because the
   webhook subscribes only to delivery events: another name shows that Brevo
   added or renamed an event type. There is no tag filter.
3. **Address check.** The processor trims the address. An address longer than
   155 bytes, or one that fails `FILTER_VALIDATE_EMAIL`, returns `MALFORMED`
   before any match. Brevo does not retry a 4xx.
4. **Event time.** `occurred_at` is the payload's `ts_event` (or `ts`). The
   receipt time replaces a missing or invalid value. It also replaces a value
   more than 5 minutes after receipt. Reason: a far-future `delivered` row
   would stop soft-bounce escalation until that time. The log line for this
   case names the user ID only.
5. **"Ours?" and user match.** `EmailEventMatcher::matchByMessageId()` decides
   (see [The Matching Rule](#the-matching-rule)). A message that this
   environment did not send returns `IGNORED`. It writes no row and no log line.
6. **Apply.** `EmailEventApplier::apply()` records the event and sets the flag
   in one transaction (see [Event Recording and the Car Chip](#event-recording-and-the-car-chip)).
7. **Plugin record.** The processor calls `sendinblueRecordEvent()` when the
   function exists (see below).

#### The "Ours?" Step

Test and production share one Brevo account. So the webhook receives events
for mail that the other environment sent. An event is "ours" only when its
message ID is in this environment's `er_email_events` `sent` rows or in
`plg_sendinblue_messages`. An address match alone never makes an event ours.
An event that is not ours sets no flag and writes no row.

A test database refreshed from production holds production's
`plg_sendinblue_messages` rows and `sent` rows. So test treats production
events for those messages as its own. The webhook has no time window for
this. The two jobs read only their 48-hour window of Brevo's data.
Production is not affected, because its database holds none of test's
message IDs.

#### The Matching Rule

The matcher normalizes both addresses with `EmailAddress::normalize()`. This
means lower case and trim, and nothing else. PHP then compares the bytes. SQL
only selects candidates, because the column collations ignore accents and
trailing spaces. Matching never uses `LIKE`, `FIND_IN_SET` or a substring.

| Step | Source | Condition | Result |
| --- | --- | --- | --- |
| (a) | `sent` row with this message ID | The row's address equals the event address | The row's user and car. Message time is the row's `occurred_at`. Two such rows give no user. |
| (b) | Plugin row with this message ID | `recipient_email` is one whole address that equals the event address, and exactly one user holds that address | That user, with `car_id` NULL. Message time is `accepted_at`. A row with more than one recipient matches no user. |
| (c) | None of the above | | No user. |

- A message-ID match whose `sent` row has another address falls through to step (b).
- Step (b) reads only the plugin row with the event's message ID. It never
  selects a row by address.
- The matcher never reads `cars.user_id` at event time.
- An event that arrives before its `sent` row exists matches by step (b). The
  row gets `car_id` NULL, and the flag is set the same way.
- The suppression import uses `EmailEventMatcher::matchUserByAddress()`. It
  matches one user by address under the same rule. See
  [Brevo Suppression List Import](#brevo-suppression-list-import-1923).
- The nightly prune blanks the address of each car's latest `sent` row once
  the row is older than 90 days. A later event for that message cannot match
  by step (a). Step (b) needs the address in the plugin row. The retention
  purge removes that address after 90 days (see
  [Retention of plugin rows](#retention-of-plugin-rows)). So the event
  matches no user, and a verification-tagged event counts as unmatched.

An event for our message with no single user (no user, or two or more users,
hold the address) returns `NO_USER_MATCH`. The webhook returns 2xx. It logs the
first 8 hex characters of the SHA-256 of the normalized address, never the
address. Only an event that carries the tag `car_verification` increments
`er_verification_settings.unmatched_recipient_count`.

The matcher gives these results a second state. When the message ID has a
`plg_sendinblue_messages` row, the result is `EmailEventMatch::noUserOnPluginRow()`
(`hasPluginRow()` is true). The processor then stores one `er_email_events`
row with `user_id` 0 and `car_id` NULL (#2611). It logs
`event "%s" matched no single user (address hash %s); stored with no owner.`
A resent event (same message ID and event) makes no second row. A second
unmatched recipient of the same message with the same event also makes no row,
because all these rows share `user_id` 0. A failed insert returns
`WRITE_FAILURE` (5xx), so Brevo retries. The row changes no owner state and
does not count in the Verification tab. The Email Delivery tab shows its
outcome with no owner link. Without a plugin row (a `sent` row only), the
processor stores no row.

Account deletion does not remove a `user_id` 0 row that holds the deleted
address. The prune removes a `user_id` 0 row after 24 months for a terminal
event (hard bounce or suppression), and after 90 days for any other event.
Deleting these rows at account deletion is tracked in #2614.

#### Date Guards

In `MODE_EVENT` (the webhook and the reconciliation), the applier compares
the message time with dates on the user. The suppression import uses
`MODE_STATE`, which skips the `join_date` and `email_address_since` guards (see
Import guards below). A failed guard writes no row and sets no flag. It logs the user ID and the name of the guard
column, so a dropped event leaves a trace.

- The message time must not be before `users.join_date` or
  `profiles.email_address_since`. Reason: the message went to an earlier
  holder of the address.
- For a bounce event (`hard_bounce`, `soft_bounce`, `blocked`, `invalid`,
  `invalid_email`), the message time must also not be before
  `profiles.email_bounce_cleared_at`. A late bounce on a message that an admin
  already cleared does not set the flag.
- A spam or unsubscribe event passes this last guard. It sets `email_blocked`
  only when its `occurred_at` is later than the user's latest admin Clear Block
  log row. An earlier event is recorded and sets nothing. With a fallback event
  time in `MODE_EVENT`, the message time is compared instead (#2480).

#### `sendinblueRecordEvent()`

The sendinblue plugin may define `sendinblueRecordEvent()` (#2355). The webhook
calls it after the apply step, and also for an event with no user. sendinblue
1.8.0 has no `sendinblueRecordEvent()`, so on that version the step is a
no-op. The plugin row does not get the event. The processor logs nothing for
this (#2355). The call is:

```php
sendinblueRecordEvent($messageId, $event, $occurredAtSeconds, $reason ?? '');
```

The third argument is an integer Unix time. If the function does not exist, the
webhook skips the call and logs nothing. If the call returns `false` or throws,
the webhook logs the `ExceptionLogSummary` of the exception (no message), and
the response does not change. The webhook does not call it for an event that is not ours.

**Escalation rules** (`EmailEventApplier`):

| Brevo event | Effect |
| --- | --- |
| `hard_bounce`, `blocked`, `invalid`, `invalid_email` | Immediately flags the owner as bounced (`profiles.email_bounced = 1`, with `email_bounced_address` set to the reported address and `email_bounced_at` set to the event time) |
| `soft_bounce` | Event row only, unless this is the 3rd or later distinct send cycle (distinct `brevo_message_id`) since the email's last `delivered` event. Then it escalates through the same bounced flag. Soft bounces before the owner's `email_bounce_cleared_at` or `email_address_since` do not count. A soft bounce of owner contact mail does not count either (#2460): the count skips a send cycle when the `plg_sendinblue_messages` row for that `brevo_message_id` has the tag `send-owner-email` in its `tags`. A cycle with no plugin row, or with null tags, still counts. The retention purge keeps the plugin row, with its tags, while an event names its message ID. So an owner contact cycle still does not count after 90 days. See [Retention of plugin rows](#retention-of-plugin-rows). The sender picks the recipient, so a full mailbox must not mark the owner bounced. Hard bounces, blocks and spam of owner contact mail still set their flags. In MODE_EVENT, a soft bounce for a message before the owner's `join_date` or `email_address_since` records no row |
| `delivered` | Event row only. Implicitly resets the soft-bounce escalation window (the count query only looks at soft bounces after the most recent `delivered` row) |
| `spam` | Flags the owner as blocked (`profiles.email_blocked = 1`, cause `spam`, with the address and event time). This is a distinct signal from a bounce |
| `unsubscribed` | The same as `spam`, with cause `unsubscribed` |

No current path writes `unique_opened`. The applier still treats it as an event
that changes no flag, and rows from earlier releases can hold it.

The flags belong to the owner, so one event flags the owner for every car.
The flag changes only when the event address is the owner's current
`users.email`. In MODE_EVENT (the webhook and the event reconciliation job),
the flag changes only when the event row is new, so a replayed event changes
neither `email_bounced_at` nor `email_blocked_at`. MODE_STATE (the
suppression-list import) applies the flag when the row exists already. The applier passes the
source (`webhook`, `reconciliation` or `import`) to the audit row. An event
for a user with no `users` row, or for the `noowner` account, writes no row
and logs the user ID.
An event for a user with no `profiles` row records the event, logs the user ID,
and sets no flag. The webhook returns 2xx in both cases, because Brevo does not
retry a 2xx.

**HTTP status contract:**

| Situation | Response |
| --- | --- |
| Matched to one user, transaction committed | 2xx |
| Not a delivery event (for example `opened`, `click`) | 2xx, logged (event name only) |
| Message not sent by this environment | 2xx, no log |
| Our message, no single user holds the address | 2xx, logged (address hash prefix only). When the message has a plugin row, one `user_id` 0 row is stored, and a failed insert gives 5xx. A `car_verification`-tagged event increments `er_verification_settings.unmatched_recipient_count` |
| Brevo prerequisites not met | 2xx, logged |
| Malformed or unparseable payload (including a top-level JSON list and a bad address) | 400, logged |
| Stored data that cannot be parsed (for example a zero message time, or a profile flag value not 0 or 1). It fails the same way on every retry. The event row is rolled back, so the log line is the only record of the event | 400, logged (no message) |
| Auth token missing, empty or wrong (an empty `BREVO_WEBHOOK_TOKEN` refuses every call) | 401, logged (hashed prefix only) |
| Method is not POST | 405, no log |
| Rate limit exceeded | 429 |
| Database read or write failure | 500, logged |
| Any other unhandled failure | 500, logged (no message) |

A failure in the apply step rolls back the event row and the flag together.
The webhook then returns 500, and Brevo can send the event again.

No log line or exception message of the webhook holds an email address. Lines
name the user ID or the address hash prefix. No `catch` block logs
`getMessage()`, because `CarRepository` copies driver error text into its
exception messages, and that text can echo an address.

The same rule applies to these files (the two Brevo cron clients and the
verification batch sender):

- `usersc/classes/Cron/BrevoEventReconciliationClient.php`
- `usersc/classes/Cron/BrevoSuppressionSyncClient.php`
- `usersc/classes/Car/VerificationBatchSender.php`

Their `catch` blocks log `ExceptionLogSummary::of($e)`. They never log
`$e->getMessage()`. A Brevo error body or a `CarRepository` message can hold
the recipient address.

`ExceptionLogSummary::of()` returns one string in this form:
`<Class> (code <code>[, SQLSTATE <x>]) at <file>:<line>`. It gives the
exception class, the code, the file name (no directory) and the line of the
throw. For a `CarDatabaseException`, it also gives the SQLSTATE. It never
includes the message. Most repository exceptions have code 0, so the SQLSTATE
and the throw place tell one failure from another. A Brevo `ApiException` gives
the HTTP status as its code.

`usersc/classes/Car/CarVerificationSendService.php` also follows the rule. When
`email()` fails, its log line does not copy the `sendinblueLastError()` text.
That text can be a raw Brevo `ApiException` message. The line gives a fixed
label after `Mailer error:`:

| Plugin text | Label |
| --- | --- |
| Starts with the SDK's `[NNN]` prefix (three digits) | `HTTP <status>` |
| Starts with `cURL error NN:` or `[0] cURL error NN:` | `no HTTP response (cURL error NN)` |
| Other text that starts with `[0]` | `no HTTP response` |
| `FAILED: Attempted to send without all required fields` | `plugin: missing required fields` |
| `FAILED: No usable recipient address` | `plugin: no usable recipient address` |
| `FAILED: The Brevo API key is not configured` | `plugin: Brevo API key not configured` |
| Any other text | `reported (text not logged)` |
| No text | `none reported` |

The SDK does not wrap a Guzzle `ConnectException` (timeout, DNS failure,
refused connection), so its text starts `cURL error` with no `[0]` prefix. The
label keeps only the cURL errno. A `FAILED:` text gets its label only on an
exact match. When `email()` returns a value that is not a boolean or `null`,
the line gives only its type (for example `string`), not the value. The plugin's own
`sendinblue` log row still holds the text. That row is upstream UserSpice code.

No response body on any status. Brevo parses no body, only the HTTP status.
The webhook never acknowledges (2xx) before the `er_email_events` write
commits. Brevo does not retry a 2xx, so an early acknowledgement of a write
that then fails would lose the event.

**Storage:** `er_email_events` (see [DATABASE.md](DATABASE.md)) is the
durable event log, keyed by user. The current-state flags it drives are on the
owner's `profiles` row: `email_bounced`, `email_blocked` and their address,
time and cause columns.

### Event Recording and the Car Chip

Events belong to the owner (#2358). `EmailEventMatcher` finds the owner first.
Then `EmailEventApplier::apply()` takes the `EmailEventMatch` result, the
address, the event name, the reason, the message ID, the time, the source and
a mode. The webhook, the reconciliation job and the suppression import each
call it once for each matched event.

**The transaction.** `apply()` runs one transaction for each event:

1. It locks the owner's `profiles` row with `SELECT ... FOR UPDATE`. Then it
   reads `users.email`, `join_date`, `email_address_since` and
   `email_bounce_cleared_at`. Every reader and writer that locks both rows
   locks `profiles` first.
2. A user with no `users` row, or the `noowner` account, gets no row.
3. The date guards run (see [Date Guards](#date-guards)). With the
   `$occurredAtIsFallback` argument (suppression import only), an admin clear
   on record for the flag also stops the event (see
   [Import guards](#brevo-suppression-list-import-1923)).
4. It inserts the event row. A duplicate changes nothing and is not new.
5. A user with no `profiles` row keeps the event row, gets a log line with
   the user ID, and gets no flag.
6. It sets the flag only when the event address is the current `users.email`.
7. `email_blocked` changes only when the compare time is later than the owner's
   latest admin Clear Block. The compare time is the event time. With a
   fallback event time in `MODE_EVENT`, it is the message time (#2480). The
   event row still stores the event time.
8. It commits. A failure rolls back the event row, the flag and the audit row,
   and throws a `CarDatabaseException`. The webhook then returns 500.

Two modes set the flag rule:

- `MODE_EVENT` (webhook and reconciliation). The flag changes only when the
  event row is new. A replayed event changes nothing, and it leaves
  `email_bounced_at` and `email_blocked_at` as they are. The join and address
  guards use the message time.
  - A fallback event time has no usable date from Brevo. For the webhook, that
    means no usable `ts_event` or `ts`, or a `ts_event` more than 5 minutes
    after receipt. For the reconciliation job, it means a missing, unparseable,
    or future date. The event row stores the receipt or run time.
  - With a fallback event time, the Clear Block compare in step 7 uses the
    message time. An event comes after its send, so a message sent at or
    before the latest admin Clear Block sets no block. A message sent after
    the clear sets the block, if the other guards pass (#2480).
  - The clear check in step 3 (`clearIsOnRecord()`) runs in `MODE_STATE`
    only. In `MODE_EVENT`, the bounce guard already uses the message time.
- `MODE_STATE` (suppression import). Brevo's blocklist is a current state, not
  an event. The flag changes when it is clear, or when its stored address
  differs from the event address under the matching rule. The join and
  address guards do not apply, because the import matched the user by the
  current address. The bounce guard and the Clear Block bound compare Brevo's
  `blockedAt`. When `blockedAt` is not usable, the job passes the run time with
  the `$occurredAtIsFallback` argument. Then an admin clear on record stops the
  event. `$occurredAtIsFallback` is accepted in both modes (#2480). Its
  clear check runs only in `MODE_STATE`.

The optional `$blockedCause` argument sets the `email_blocked_cause` that the
profile stores. It is allowed only for a suppression event in `MODE_STATE`.
The import uses it to set `blocklist` for Brevo's `adminBlocked`, while the
event row stays `unsubscribed`.

The applier cuts `reason` to 255 characters of valid UTF-8
(`mb_substr(mb_scrub($reason, 'UTF-8'), 0, 255)`) before the insert.

- **Write rule.** `CarRepository::insertOwnerEmailEvent()` inserts with
  `ON DUPLICATE KEY UPDATE er_email_events.id = er_email_events.id`. The first
  write of an event wins. A replay or a Brevo retry with another `occurred_at`
  or `reason` changes nothing. The unique key is
  `(user_id, brevo_message_id, event)`.
- **Car on the row.** A `sent` row has the car, because it starts that car's
  send cycle. A row from a step (a) match has the car of the matched `sent`
  row. A row from a step (b) match has `car_id` NULL.
  The #2358 migration does not clear `car_id`, so a row written before it keeps
  its car until the prune deletes it.
- **No owner, no row.** A user that does not exist and the `noowner` account
  get no row. The webhook still returns 2xx.
- **One escalation for each owner.** The soft-bounce count and the flag write
  run once for the owner. The count is keyed by `user_id` and by the exact
  address (`COLLATE utf8mb4_bin`), so a former holder of the address, or an
  accent variant of it, does not count.
- **Owner contact soft bounces do not count (#2460).** The count query adds
  `NOT EXISTS` on `plg_sendinblue_messages` with `FIND_IN_SET` on `tags`. When
  the plugin table or its `tags` column does not exist, the query runs without
  this filter. `CarRepository` checks `information_schema` once for each
  instance and caches the result.

**What the dashboard chip shows.** A car shows the rows of its owner after
the car's cycle start. The cycle start is the car's latest `sent` row
(`car_id` = the car and `user_id` = the car's owner). The chip counts that
`sent` row and each later non-`sent` row with `user_id` = the car's owner
that meets one of these rules:

- A later row with `car_id` = the car counts.
- A later row with the same `brevo_message_id` as the car's `sent` row counts,
  whatever its `car_id`. The #2358 migration collapsed duplicate rows and kept
  the `car_id` of the lowest-id row. So a `delivered` for this car's message
  can carry the ID of another car of the owner. A `local:` ID never matches,
  because no webhook row has one. An empty ID never matches.
- Another later row with `car_id` NULL counts only when its event is a hard
  bounce (`EmailEventApplier::HARD_BOUNCE_EVENTS`) or a suppression event
  (`spam`, `unsubscribed`).
- Any other later row with the `car_id` of another car does not count.

So:

- A `delivered` row with `car_id` NULL does not change the chip. It comes from
  mail that matched no verification send, for example a password reset. It
  does not show whether the verification email arrived.
- A `hard_bounce` row with `car_id` NULL changes the chip of every car of the
  owner whose cycle started before it. A hard bounce stops all mail to the
  owner.
- A row from before a car's cycle start does not change that car's chip.
- A car with no cycle start shows only the rows with its own `car_id`.
- After a car transfer, the new owner sees the car as not sent. The previous
  owner's rows do not show, and the transfer changes no row.

The readers are `CarRepository::findLatestEmailEventsByCarIds()` and
`CarRepository::findLatestEmailEventPerCarWithPrecedence()`. Both use
`findCarCycleEvents()`.

**Car delete, merge and account deletion.**

- A car delete sets `car_id` to NULL on the car's rows. The events stay with
  the owner.
- A car merge moves `car_id` from the merged car to the surviving car. It
  changes no other column.
- An account deletion runs a privacy step first, in its own transaction
  (`AccountDeletionPrivacyStep`). The step locks the profile row
  (`SELECT ... FOR UPDATE`). This is the same lock that the event step takes
  first. So no event row for the user can arrive between the address read and
  the deletes. The step reads the user's addresses from the profile, the user's
  event rows, the user's cars and the user's `er_deleted_user_addresses` row.
  It deletes the user's `plg_sendinblue_messages` rows, then the user's event
  rows, then the profile, then the holding row. It skips an address that is
  another user's current `users.email`. If the plugin table is absent, the step
  logs this and continues. If the step fails, it rolls back and logs a CRITICAL
  line with the user ID, the stage and the exception class. The hook then
  continues with the car cleanup. The step logs a summary line, whether it
  committed or rolled back.

  **Holding row.** Upstream `deleteUsers()` deletes the `users` row before the
  hook runs, so the step cannot read `users.email` or `users.email_new`. The
  trigger `users_delete_capture_addresses` copies both addresses into
  `er_deleted_user_addresses` when the row is deleted. The step reads them
  from there. So a stale `email_address_seen` and a pending `email_new` are
  covered. The step deletes the holding row in the same transaction. After a
  failed step, the row stays and a rerun has the addresses. See
  [DATABASE.md](DATABASE.md#er_deleted_user_addresses---addresses-of-a-deleted-user-2419).

  **Rerun.** After the CRITICAL "privacy step failed" line, an admin runs
  `30-Rerun-Deletion-Privacy-Step.php` for the user ID. See
  [FIX_SCRIPTS.md](FIX_SCRIPTS.md#rerun-the-deletion-privacy-step-30-rerun-deletion-privacy-stepphp).

  The address sources include `cars.email` of the user's cars. On a
  transferred car, this field can hold the old address of a previous owner.
  So the step can delete the plugin mail-log rows of that person. This
  over-deletes log rows. It does not leak data.

  Known gap:

  - Nothing retries a failed privacy step. An admin must run the rerun script.
    See [#2421](https://github.com/elan-registry/registry/issues/2421).

### Event Retention

`BrevoEventReconciliationJob` prunes `er_email_events` after each run, with
two cutoffs (`CarRepository::deleteEmailEventsOlderThan()`):

| Rows | Kept for | Constant |
| --- | --- | --- |
| Terminal events (`hard_bounce`, `blocked`, `invalid`, `invalid_email`, `spam`, `unsubscribed`) | 24 months | `TERMINAL_RETENTION_MONTHS` |
| `soft_bounce`, `delivered`, `sent`, `unique_opened` and unknown event names | 90 days | `SHORT_RETENTION_DAYS` |
| The latest `sent` row of each car, when its `user_id` is the car's current owner | Kept. Its `email` is set to `''` only when the row is older than 90 days | — |

- **Why the latest `sent` row stays.** It starts the car's send cycle. The
  prune removes only its address, and only when the row is older than 90 days.
  A `sent` row does not reset the soft-bounce count. The count resets only on
  a `delivered` row, on `email_bounce_cleared_at` and on `email_address_since`.
- **Rows of a previous owner.** After a car transfer, the car's latest `sent`
  row can have the previous owner as `user_id`. The prune does not keep that
  row. It ages out after 90 days like any other row.
- **Soft-bounce count.** Both rows use the 90-day cutoff. So the prune
  deletes every soft bounce that is older than a `delivered` row it deletes.
  A pruned `delivered` row cannot let an older soft bounce count again.
- **Plugin rows.** See [Retention of plugin rows](#retention-of-plugin-rows).
- **Switch off.** The prune runs with the verification switch off.
- **After a failed backfill.** The prune runs in a `finally` block, so a
  failed backfill does not stop it. The backfill failure still reaches
  `run()`.
- **Argument check.** The method throws `\InvalidArgumentException` when the
  terminal cutoff is not before the short cutoff, so swapped arguments fail.
- **Second run.** A second run with the same cutoffs changes no row.

**Out of scope for #1887** (historical; see that issue's non-goals): no
outbound Brevo API calls of any kind (webhook *registration* is #1888,
blocked-contacts *import* is #1923, nightly *reconciliation* is #1889), and
no admin UI rendering of the per-car event history. Later issues added the
admin UI: the unmatched-recipient counter (#2085, see the Status Indicators
list above) and the latest event of each car in its Status chip (#2361).

### Retention of Plugin Rows

The table `plg_sendinblue_messages` must keep a recipient address for 90 days
or less. The upstream sendinblue plugin 1.8.0 has no retention setting for
this table. The Registry sets the limit with a daily purge job.
`RetentionPurgeJob`
([#2384](https://github.com/elan-registry/registry/issues/2384)) runs once a
day. Its `SendinblueMessagesRetentionRule` applies the rules below. See
[CLASSES.md](CLASSES.md#retention) for the classes.

Go-live needs no one-time purge. The first run handles the rows that
are already older than 90 days. Do not delete old rows by hand with
`DELETE ... WHERE accepted_at < ...`. That SQL also deletes the rows that an
event still names, and then owner contact soft bounces count again (#2460).

The window is the constant `RETENTION_SENDINBLUE_MESSAGES_DAYS` in
`usersc/includes/config.php`. It is 90. A unit test fails if the value is
more than 90, because `app/owner/privacy.php` promises 90 days.

**What the rule does with a row older than 90 days** (by `accepted_at`):

| An `er_email_events.brevo_message_id` names the row | Result |
| --- | --- |
| No | The rule deletes the row. |
| Yes | The rule keeps the row, with its `message_id` and `tags`. It sets `recipient_email` to an empty string. |

A row that is not older than 90 days does not change.

- **Soft bounces.** The kept row still holds the tag `send-owner-email`. So a
  soft bounce of owner contact mail still does not count for that send cycle.
  See the `soft_bounce` row in the event table.
- **Step (b).** A cleared row has no address. A later event for that message
  matches no user by step (b). See the address-match steps above.
- **Switch.** The job runs with the verification switch off.
- **Missing table.** The rule first checks `information_schema` for
  `plg_sendinblue_messages`. If the table does not exist, the job writes one
  skip line and deletes nothing. The run succeeds. A failed check, or any
  error on the delete or the clear (also a missing `er_email_events`), is a
  failure.
- **Other database error.** The rule fails and the other rules still run.
  The run counts as a failure: the job stamps `last_failure_at`, pings
  `/fail` and writes one `CronJobFailure` line.
- **Log.** The job writes one line for each rule under the category
  `RetentionPurge`. A line holds the rule name and counts, never an address.

### Admin Email Delivery Tab (#2102)

The Email Delivery tab on the Registry Management page shows whether mail
arrived. It lists every kind of mail.

**Data sources.** The tab reads two tables. It never writes to them.

- `plg_sendinblue_messages` provides the mail rows. It holds the mail that the
  sendinblue plugin accepted.
- `er_email_events` provides the Brevo webhook events. Each event attaches to
  one mail by `brevo_message_id`. The join compares IDs as `utf8mb4_bin`, because
  Brevo message IDs are case-sensitive. `sent` events are not joined.
- Events never attach by address. A match uses the message ID only.

**Outcome map.** The event name sets the outcome. The map is
`ElanRegistry\Email\DeliveryOutcome`.

| Event name | Outcome | Label |
| --- | --- | --- |
| `delivered` | `Delivered` | Delivered |
| `hard_bounce`, `invalid`, `invalid_email` | `HardBounce` | Hard bounce |
| `soft_bounce` | `SoftBounce` | Soft bounce |
| `blocked` | `Blocked` | Blocked |
| `unsubscribed` | `Unsubscribed` | Unsubscribed |
| `spam` | `SpamComplaint` | Spam complaint |
| No event | `None` | No outcome |

Event names that the map does not list, such as `sent`, are not an outcome.
The hard-bounce names follow `EmailEventApplier::HARD_BOUNCE_EVENTS`.
`blocked` is in that list, but it keeps the `Blocked` outcome.

**Chosen outcome.** A mail can have several events. The tab uses the event with
the latest `occurred_at`. If two events share a time, the tab uses the event with
the higher `er_email_events.id`.

- A soft bounce followed by a delivery shows `Delivered`.
- A delivery followed by a bounce shows the bounce.

**Filters.** Each filter is a URL parameter on `tab=email-delivery`. The filters
combine.

A recipient filter puts the address in the URL. So the address goes into the
browser history, the server access log, and the Cloudflare request log. This is
an accepted risk for v2.31.1: only an admin can open the tab, and a URL filter
can be bookmarked.

- `email`: the whole recipient address. The column collation makes the match
  case-insensitive. An invalid address gives no recipient filter. The input
  keeps the invalid address and marks it as not valid.
- `tag`: one tag from the plugin's comma-separated `tags` value. The plugin
  trims each stored tag and folds its commas to spaces (`sendinblueStoredTags()`).
  The tab folds a comma in the input to a space the same way. The tab does not
  decode HTML entities. It reads the value with `ElanRegistry\Input::raw()`,
  which does not encode it. The plugin's `delivery_logs.php` decodes only
  because it reads `Input::get()`, which encodes.
- `outcome`: `all` (default), one outcome from the map, or `stale`. `stale`
  shows "No outcome after N hours". It lists mail with outcome `None` that Brevo
  accepted more than N hours ago. `None` means that the mail has no outcome event
  of any kind. A mail whose only event is `unsubscribed` or `spam` has that
  outcome, so it is not stale.
- `hours`: an integer from 1 to 720. The default is 2. The value applies to
  `stale` only.
- `page`: an integer of 1 or more.

An invalid value gives its default. It never gives an error.

**Count line.** The counts cover all filtered mail, on every page, not only the
50 rows on the current page.

**Paging.** Each page shows 50 mail. A page number past the last page shows the
last page.

**Limits.**

- The tab shows only mail accepted inside the retention window. The window is
  the constant `RETENTION_SENDINBLUE_MESSAGES_DAYS` in `usersc/includes/config.php`,
  which is 90 days. Older mail does not appear, even when a webhook event names it.
- An event for an address that no single user holds shows with an outcome and
  no owner link (#2611). Only mail with a `plg_sendinblue_messages` row gets
  such an event row. A mail with no event shows No outcome.
- A mail can show No outcome although Brevo delivered it, when no event was
  stored (for example, the event never arrived, or it arrived before #2611).
- The tab joins events on the message ID only. It shows one outcome for each
  message, not for each recipient.
- The plugin table has no index that leads with `accepted_at`, so the window
  query scans `plg_sendinblue_messages`. A recipient filter can use the
  `recipient_accepted` index. The plugin owns this table, so the Registry does
  not add an index to it.
- Owner and car links come only from the chosen event row. A mail with no event
  has no owner or car link. A `user_id` or `car_id` that is not a positive
  integer (for example 0, for an address that no single user holds) also
  gives no link.
- An old plugin table has no `tags` column. The tab then hides the tag filter.

**Admin only.** Only admins see the tab.

- The tab key is not in `$validTabs` for a non-admin. A request with
  `tab=email-delivery` opens the default tab.
- The tab include checks `hasPerm([2])` again.

**No Refresh and no Brevo call.** The tab has no Refresh action. It makes no
Brevo API call. It reads database rows that already exist.

For a manual check of one mail, open `usersc/plugins/sendinblue/delivery_logs.php`.
Only master accounts can open it. The plugin directory is outside Git (see
[Overview](#overview)), so this path is not a link.

### Address-Match Rule (#2356)

A block or a bounce is tied to the address that caused it. The stored flag
applies only while that address is the owner's current address. A block or
a bounce with no stored address applies (fail closed):

| Stored `_address` | Result for `email_blocked` and `email_bounced` |
| --- | --- |
| Equals the current `users.email` | The flag applies |
| Differs from the current `users.email` | The flag does not apply |
| NULL or empty | The flag applies (fail closed) |

- The compare normalizes both sides. PHP uses
  `EmailAddress::normalize()` (trim, then lower case).
  SQL uses `LOWER(REGEXP_REPLACE(<column>, '^[[:space:]]+|[[:space:]]+$', ''))`,
  because MySQL `TRIM()` removes spaces only. SQL then compares with
  `COLLATE utf8mb4_bin`, so the compare is byte-exact, as PHP `===` is.
- The two forms agree for an ASCII address with leading or trailing white
  space from the set `[ \t\n\r\x0B]`. The known differences: PHP `trim()`
  removes `\0` and SQL does not. SQL removes `\f`, a no-break space and other
  Unicode spaces, and PHP does not. MySQL `LOWER()` lowers non-ASCII letters,
  and PHP `strtolower()` does not. Address validation rejects these
  characters.
- `email_opted_out` applies whatever the address. A change of address does not
  end an opt-out.
- A write path never clears a flag only because its address does not match. A
  flag for an old address stays in the row. It applies again if the owner
  changes back to that address.

Two methods in `CarRepository` apply this owner-level rule:

- `effectiveEmailFlags(int $userId)` returns an `EffectiveEmailFlags` object.
  PHP code uses it: the send guard, the Brevo suppression import, the admin
  user form, the Email on file row and the account notice.
- `emailFlagActiveSql(string $flag)` returns the SQL form on the aliases `p`
  (`profiles`) and `u` (`users`).

**One address.** A verification send mails `users.email`. `cars.email` is
only a copy, and no deliverability check reads it. The verification
eligibility query, the queue pills (Pending, Bounced, Blocked, Opted out)
and the queue columns `email_blocked_active` and `email_bounced_active` use
`emailFlagActiveSql()`. A car that the batch skips because of a flag shows
under the pill of that flag, not as Pending. `CarVerificationSendService::sendOne()`
checks `effectiveEmailFlags()` before it mails.

See [CLASSES.md](CLASSES.md#effectiveemailflags) for the object and the method
signatures.

### Confirmed-Change Rule (#2356, replaces #1890)

Only a confirmed change of email address clears a bounce and a block. A
confirmed change is a successful UserSpice email-verification flow (the owner
clicks the vericode link). The `verifySuccess` hook is the only path that
clears.

**Password change (#2853):** `usersc/user_settings.php` keeps the email link
valid when one submit changes the email address and the password. A password
change in a later submit cancels the pending email change: it sets
`users.email_new` to NULL, writes a new `users.vericode`, and tells the owner.

**Timing:** The hook runs after a successful vericode confirmation and before
the owner-field sync that copies the new address to the cars (see
`usersc/plugins/hooker/hooks/sync_owner_email_on_verify.php`).

**Method:** The hook makes one call:
`CarVerificationManager::clearFlagsForConfirmedEmailChange(int $actingUserId, int $userId): bool`.
The manager opens a transaction and calls
`CarRepository::clearFlagsForConfirmedEmailChange(int $userId): ?array`. The
repository does these steps:

1. It locks the `profiles` row and the `users` row (`SELECT ... FOR UPDATE OF p, u`),
   and reads `users.email`. It locks `profiles` first, the same order as
   `Owner::update()`. A `STRAIGHT_JOIN` sets this order.
2. It compares the normalized `users.email` with `email_address_seen`.
3. If they are equal, it writes nothing. A re-verify of the same address clears
   nothing.
4. If they differ, it clears `email_bounced` with its address and date, and sets
   `email_bounce_cleared_at`. It clears `email_blocked` with its address, date
   and cause. It sets `email_address_since` to now and `email_address_seen` to
   the normalized address. A flag whose stored address is the current
   `users.email` stays set. Only a flag for another address, or a flag with no
   stored address, is cleared (#2411).

The upstream admin user form changes `users.email` and does not update
`email_address_seen`. So the next `verifySuccess` must not clear a flag set
for the new address after an admin edit.

`email_opted_out` stays set. The hook does not pass the address, because the
repository reads `users.email` under the lock.

**Logging:** For each flag that the repository clears, the manager writes one
flag-change `logs` row with source `email_change`. After the commit, it logs a
cleared flag that had no recorded address as a data-integrity anomaly under
`LOG_CATEGORY_EMAIL_BOUNCED`. This applies to `email_bounced` and to
`email_blocked`. The log row holds the user ID and the flag name, and no
address. A no-op confirmation writes no log line.

**Exception safety:** The clear and its audit rows run in one transaction. The
hook calls the manager in its own `try`/`catch` block, separate from the
owner-field sync. A database failure in the clear does not stop the sync, and
the reverse is also true. The hook logs each failure and continues.

**Paths that do not clear:**

- The direct change when email verification is off (`email_act = 0`).
  The upstream code in `usersc/user_settings.php` writes the new `users.email`.
  The `owner contact` block then calls `AccountContactSaver::save()`, which
  passes the address to `Owner::updateProfileAndSync()`, which records it and copies it to the cars.
  No `verifySuccess` hook runs. The flags
  stay in the row. The address no longer matches, so the readers ignore a block
  or bounce for the old address. The page does not call the manager.
- `Owner::update()`. It never clears a flag.

### `email_address_since` and `email_address_seen` (#2356)

`profiles.email_address_seen` holds the last normalized address that the
registry saw. `profiles.email_address_since` holds the time of the last change.
Event and import matching (#2359) uses `email_address_since`.

**Writers.** A writer sets both columns when the normalized address differs from
`email_address_seen`. A change of case or white space only is not a change.

| Writer | Notes |
| --- | --- |
| `Owner::update()` | Locks the `profiles` row (`SELECT email_address_seen ... FOR UPDATE`) before any write, then writes `users.email` and both columns in one transaction. The `email_act = 0` path and the admin owner edit use it, and `updateProfileAndSync()` calls it. It writes the columns only if the owner has a `profiles` row. |
| `CarRepository::clearFlagsForConfirmedEmailChange()` | The `verifySuccess` hook. It cannot join the upstream `users.email` write in `users/verify.php`, so an event between the two writes can see the new address with the old `email_address_since`. This risk is accepted. |

**Exception: the upstream admin user form.** The form
(`users/views/_admin_user.php`) changes `users.email`, runs no hook, and sets
neither column. The registry does not edit
upstream files and the form has no hook after the write. After such an edit,
`email_address_seen` still holds the old address. The first `verifySuccess` of
the new address counts as a change: it clears the flags for the old address
and sets both columns. A second `verifySuccess` of the same address clears
nothing. `Owner::create()` is also an exception, but no production code calls
it.

**Related**:

- `UserSpice user email-verification flow` — `users/verify.php`, triggered via
  a clickable vericode link the owner receives via email
- `sync_owner_email_on_verify` hook — runs the flag clear plus the
  owner-field sync to `cars.email` on every confirmed email change
- `CarRepository::setProfileBounced()` — the write method that sets the bounce
  flag (forbids writing a null/empty address at the same time)

### Brevo Event Reconciliation (#1889, #2359)

**Job:** `BrevoEventReconciliationJob` (`usersc/classes/Cron/`). The webhook
can lose an event (a dropped POST, a Brevo outage, a 5xx that Brevo stops
retrying). The job reads the same events from Brevo's statistics API and
applies them through `EmailEventMatcher` and `EmailEventApplier`, in
`MODE_EVENT`. A backfilled event flags the owner as a live event does. The job
passes the source `reconciliation` to the audit row. It runs with the
verification switch off.

- **All registry mail.** The job applies events of every message that this
  environment sent. It skips an event of another environment silently
  (not ours).
- **One fetch for each event type.** The job asks Brevo for one page of 1000
  events for each type, over the last 48 hours. A mixed page could let
  `delivered` events push a bounce out of the page. The job maps each API
  type name to the webhook event name and records the event under the webhook
  name. So a backfilled row and a webhook row of one event are one row.

  | Brevo API type | Webhook event name |
  | --- | --- |
  | `hardBounces` | `hard_bounce` |
  | `softBounces` | `soft_bounce` |
  | `blocked` | `blocked` |
  | `invalid` | `invalid_email` |
  | `spam` | `spam` |
  | `unsubscribed` | `unsubscribed` |
  | `delivered` | `delivered` |

- **Input checks.** The job skips an address longer than 155 bytes, or one that
  fails `FILTER_VALIDATE_EMAIL`, and counts it in `invalidAddressCount`. It
  treats an event date more than 5 minutes after the run time as missing, and
  uses the run time. It passes that run time to `apply()` as a fallback. The
  Clear Block compare then uses the message time (#2480).
- **Unmatched events.** When the message has a plugin row, the job stores one
  `user_id` 0 row through `EmailEventApplier::recordUnmatched()` (#2611). A
  write failure counts in `skippedCount`, and the job continues. The job
  increments the unmatched recipient counter only for a `car_verification`-tagged
  event of our mail with no single user.
- **Bad stored data.** A stored value that cannot be parsed (for example a
  zero message time) fails the same way on every run. The job counts the
  event in `skippedCount`, logs the `ExceptionLogSummary`, and continues with
  the next event.
- **Summary** (`ReconciliationSummary`): `matchedCount`, `unmatchedCount`,
  `skippedCount`, `eventTypeCounts` (keyed on the webhook event name),
  `eventsExamined`, `invalidAddressCount`, `pagesFetched` (one for each event
  type whose poll succeeded), `pollFailed`, `counterFailureCount` and
  `notConfigured` (Brevo is not set up here, so no poll ran, and script 27
  shows an info notice in place of the result). Each count is per event. `eventsExamined` is not the sum of the other counts,
  because an event that is not ours, and an unmatched event without the tag,
  add to no count.
- **Privacy.** No log line holds an address. A `catch` block logs the
  `ExceptionLogSummary` of the exception, not its message.

### Brevo Suppression List Import (#1923)

Brevo maintains an account-level suppression list (`GET /v3/smtp/blockedContacts`)
of addresses it will no longer deliver to — hard bounces, spam complaints, and
unsubscribes — separate from and predating any per-event webhook coverage. A
suppressed address produces no bounce and no delivery event, just silence, so
without importing this list the registry keeps re-sending verification mail to
addresses that can never receive it.

**Job:** `BrevoSuppressionSyncJob` (`usersc/classes/Cron/`), the second job
registered under `users/cron/`, alongside #1889's reconciliation job. Applies
every suppression through the same `EmailEventApplier` the webhook and
reconciliation job use, so an imported suppression flags the owner identically
to a live event. The job matches one user by address
(`EmailEventMatcher::matchUserByAddress()`), under the
[matching rule](#the-matching-rule). A blocklist entry has no message ID, so
the message-ID steps do not apply. The user needs no car. An address that no
user holds, or that two users hold, is counted as unmatched and sets no flag.
The job calls `apply()` once for the matched user with `MODE_STATE`. It stores
an owner-level row (`car_id` NULL) under a message ID that it builds from the
address, the reason code and `blockedAt`. The ID is a prefix and an MD5 hash.
The prefix is `suppression-import-blocklist-`
(`CarRepository::ADMIN_BLOCK_MESSAGE_ID_PREFIX`) for `adminBlocked`
and `suppression-import-`
(`CarRepository::SUPPRESSION_IMPORT_MESSAGE_ID_PREFIX`) for all other codes. The paused-email notice reads
the prefix to tell an admin block from an unsubscribe (#2500). Admin-block
rows from before #2500 have the old prefix. Without a repair, a re-run writes
a tagged second row beside each one, and the old row still names an
unsubscribe. So for an
`adminBlocked` contact with a matched owner, the job first changes the ID of
the owner's old row (event `unsubscribed`, the old prefix and the same hash)
to the tagged ID (`CarRepository::retagOwnerEmailEventMessageId()`). When the
owner already has the tagged row, the method deletes the old row instead.
After a full backfill, no untagged admin-block row remains for a contact that
is still on Brevo's list. The job has no dry-run mode, so each run makes this
change. `er_email_events` has no audit trigger, so the job writes one log line
for each contact whose rows it changes or deletes, with the number of rows. A
failed retag is logged with no address, and `apply()` still runs: the retag
repairs only the notice text. When `apply()` then writes the tagged row, the
next run deletes the old row.
In `MODE_STATE`, `apply()` writes no
row when the owner already has a row for the same address and the same cause
group. A cause group is a set of event names, one of these: all
`HARD_BOUNCE_EVENTS` names, `spam`, or `unsubscribed`. An `adminBlocked`
import (the tagged prefix) is a group of its own: only an earlier tagged
admin-block row stops it. An earlier `unsubscribed` row from a real unsubscribe
does not, so the notice names both causes. An untagged import of another
reason code still counts a tagged admin-block row as `unsubscribed`. For an
`adminBlocked` import, when the flag is already set for the same address, the
flag step keeps the stored cause. Otherwise it sets the `blocklist` cause,
unless a later admin Clear Block stops it. The check uses
`CarRepository::hasOwnerEmailEventForAddress()`, or
`CarRepository::ownerBlockEventCauses()` for an admin block. It does not compare
the source, so a row from the webhook, the reconciliation job
or an earlier import counts. The time rule depends on the group (#2529):

- For `spam`, `unsubscribed` and an admin block, `apply()` reads
  `CarRepository::latestBlockClearAt()` once. It passes the time as an
  exclusive bound (`occurred_at > ?`) to both repository methods. A row from
  before the latest block clear (admin or email change) does not count. The
  import then writes a new row after the clear. With no clear, the bound is
  `null` and a row of any date counts.
- For the hard-bounce group (`hard_bounce`, `blocked`, `invalid`,
  `invalid_email`), `apply()` passes `null`. A row from before an admin clear
  still counts (#2502).

An unchanged Brevo entry after a clear has the same `blockedAt` and the same
message ID hash. The check finds no row after the clear, but the insert hits
the unique key. The result is not new, and no repeat row appears. A webhook
row from before the clear no longer stops an import entry for the same block.
If Brevo still lists that entry after the clear, the import writes one row
with the pre-clear date. The notice ignores it, and the unique key stops a
repeat. When a row after the bound (or any row, for a hard bounce) counts,
the result is not new. The address check and the flag step still run, so the
import sets the flag again when it is clear and no guard stops it. A webhook
row followed
by an import of the same block gives one row. When the owner's flag still
applies, the run summary counts that contact as "already flagged" only. A
repeat run writes no second row. `MODE_EVENT` keeps the unique-key rule
`(user_id, brevo_message_id, event)`.

The event history therefore holds one row per address and cause since the
latest block clear. A new `spam`, `unsubscribed` or admin block after a clear
that only the import sees gets a new row, so the notice names it (#2529). A
new hard bounce after an admin clear writes no second row. The Status chip
still shows it, because the chip reads the profile flags before the event rows.
A webhook row for a verification send has the `car_id` of that car. On the
owner's other cars, the Bounced chip then shows no reason text, because no
owner-level row exists for that block. A webhook row for other mail has no
`car_id` and shows on every car.
The job passes the source `import` to the audit row. The reconciliation job
passes `reconciliation`. The job runs with the verification switch off.

**Input checks.** The job skips an address longer than 155 bytes, or one that
fails `FILTER_VALIDATE_EMAIL`, before any match. The summary counts it in
`invalidAddressCount`. The log line holds the address hash prefix only.

**Time.** `blockedAt` is the event time. The job uses it only when it is a
non-empty string that parses to a positive time, and that time is not more than
5 minutes after the run time (`MAX_FUTURE_SECONDS = 300`) after the Paris
conversion below. The webhook and the
reconciliation job use the same 5-minute cap. Any other value is "no usable
date": a missing value, a value that is not a string, an empty string, a string
that does not parse, a non-positive time, or a time more than 5 minutes after
the run time. For no usable date, the job logs a warning with the user ID, not
the address, and uses the run time as the event time. It also tells
`apply()` that the time is a fallback. See Import guards.

**Paris time.** Brevo writes `blockedAt` as Paris local time with a `Z`
suffix (#2501). On test, two blocks from 2026-10-22 came back exactly 2 hours
after the epoch `ts_event` of their webhooks (`20:52:44.000Z` against
18:52:45 UTC, and `20:00:53.000Z` against 18:00:53 UTC). That is the CEST
offset (UTC+2). On 2026-10-25, the first day of CET, the API still returned
the same values. So Brevo applies the Paris offset of the event date, not the
offset of the request date. `BrevoSuppressionSyncJob::parseBlockedAt()` reads
a value with a zero offset (`Z`, `+00:00`) or no zone as `Europe/Paris` wall
time. The Paris DST rules give 2 hours in summer and 1 hour in winter. A
non-zero offset is a real offset, and the job keeps it. In the repeated hour
of the change to CET, PHP picks the CET reading (measured on PHP 8.5.12), so
a block in the first pass of that hour can be 1 hour late. Before #2501, the
job read `Z` as UTC. A run within 2 hours of a block rejected the value and
used the run time. A later run stored the
time 1 or 2 hours late. The job does not correct the rows that it wrote
before the change. The synthetic message ID uses the raw string, so the change
writes no second row for an entry that is already imported.

**Window.** The nightly run asks Brevo for the last 48 hours only. It does not
find a blocklist entry that is older. An owner can change back from address B
to a blocked address A through the `email_act = 0` path or an admin edit. The
nightly run then does not set `email_blocked` again. Run the full backfill
(script 28) to restore it. The next send to A also gives a `blocked` event that
sets `email_bounced`.

**Two fetch modes:**

- **Nightly incremental** (`execute()`, via the guarded `run()`) — one bounded
  page over a 48-hour lookback window, matching #1889's shape. It first calls
  `BrevoSuppressionSyncClient::readiness()` (#2480). When Brevo is not set up
  (no `plg_sendinblue` table, or no key), no poll runs and the run succeeds.
  When the settings read fails, the SDK does not load with a key set, or the
  poll fails, the job calls `markRunFailed()` and its summary line says
  `incremental run FAILED`. See DEPLOYMENT.md, "What a `/fail` means".
- **Manual full backfill** (`runFullBackfill()`, reachable only from the admin
  script's `runNowWithSummary()`, never from the scheduled path) — walks the
  entire suppression list with no date window, bounded by a page-count safety
  cap.

**Reason-code mapping** (Brevo's raw `reason.code` → the event name applied):

| Brevo reason code | Applied event | Effect |
| --- | --- | --- |
| `hardBounce` | `blocked` | sets the owner's `email_bounced` |
| `contactFlaggedAsSpam` | `spam` | sets the owner's `email_blocked`, cause `spam` |
| `unsubscribedViaEmail`, `unsubscribedViaMA`, `unsubscribedViaApi` | `unsubscribed` | sets the owner's `email_blocked`, cause `unsubscribed` |
| `adminBlocked` | `unsubscribed` | sets the owner's `email_blocked`, cause `blocklist` |
| anything else | (none) | logged, tallied under `'unrecognized'`, skipped |

`adminBlocked` maps to the event `unsubscribed` rather than `blocked`
deliberately: it means a human suppressed the address at Brevo, a suppression
decision rather than evidence the mailbox is dead. Only the cause on the
profile is `blocklist`. The job passes `blocklist` as the `$blockedCause`
argument of `apply()`. Before #2359 the cause was `unsubscribed`. The event
names, the Status chip and the prune do not change. See the job class's own
docblock for the full rationale and the count-accuracy notes behind its
`SuppressionSyncSummary` return value.

**Shared blocklist.** Test and production share one Brevo blocklist. An
unsubscribe from test mail, at an address that a production user holds, flags
that user in production. This is by design: Brevo already blocks the address
for the whole account, so production mail to it would not arrive.

**Bad data.** A value that cannot be parsed, or a stored profile flag value not 0 or 1,
fails the same way on every run. The job counts the contact in `skippedCount`, logs the
`ExceptionLogSummary`, and continues with the next contact.

**Skipped contacts:** A contact whose flag step was not run counts as skipped in
the summary, not matched. This includes an owner with no `profiles` row, a date
guard that failed, an entry with no usable date after a clear that is later
than `email_address_since`, and an address that is not the current
`users.email`.

**Import guards.** `MODE_STATE` skips the `join_date` and
`email_address_since` guards. The bounce guard and the Clear Block bound
compare `blockedAt`. So an entry whose `blockedAt` is not later than the
owner's latest admin Clear Block does not set `email_blocked`. The import does
not increment the unmatched recipient counter. A blocklist entry has no
verification tag.

**No usable date after an admin clear (#2426, #2482).** The run time is
always later than an admin clear. If the job compared it with the clear, the
next import would set a cleared flag again. So an entry with no usable
`blockedAt` is skipped when a clear that counts is on record for the flag that
the entry sets. The skip happens in `EmailEventApplier::apply()`, after the
date guards and before the event row insert. The applier writes no event row
and no flag-change row. It logs the event name and the user ID, not the
address. The summary counts the contact as skipped.

| Brevo reason code | Flag the entry sets | Skipped when |
| --- | --- | --- |
| `hardBounce` | `email_bounced` | `email_bounce_cleared_at` is later than `email_address_since` |
| `contactFlaggedAsSpam`, `unsubscribedVia*`, `adminBlocked` | `email_blocked` | `CarRepository::latestFlagClearAt()` finds an admin Clear Block for the owner later than `email_address_since` |

Rules:

- A bounce clear does not guard `email_blocked`, and a Clear Block does not
  guard `email_bounced`. Each flag follows its own clear.
- A clear guards a no-date entry only when it is later than
  `email_address_since`. The compare is strict. A clear at the same second
  does not count.
- A clear for an earlier address does not count. A confirmed email change
  writes `email_bounce_cleared_at` at or before `email_address_since`, so that
  clear does not count. The flag applies at the run time.
- When `email_address_since` is NULL or not a valid datetime, or the clear
  time is not a valid datetime, any clear counts. This is the fail-closed
  rule from #2426. A NULL or invalid date writes a log line that names the
  value, for example "owner 42: email_address_since is NULL".
- With no clear that counts, an entry with no usable date still sets the flag,
  with the run time as its time. The first import does not change.
- An entry with a usable date follows the normal guards. Brevo's `blockedAt`
  must be later than the clear.
- A later real block still arrives through the webhook and the reconciliation
  job. Those paths carry a dated event.
- Clearing the UserSpice logs removes the Clear Block times. Then
  `latestFlagClearAt()` finds nothing, and the import has no lower bound for
  `email_blocked`. `email_bounce_cleared_at` is a profile column, so the log
  clear does not remove it.

**Admin UI:** `app/admin/scripts/maintenance/28-Reconcile-Brevo-Suppressions.php`
— the manual "run now" wrapper, sharing `27-Reconcile-Brevo-Events.php`'s
gate/two-phase-UI pattern. Both scripts render their run's summary inline
(matched/unmatched/skipped counts, a per-event-type or per-reason-code
breakdown, and warnings when the run was incomplete or something was skipped)
rather than requiring a trip to Admin → Logs — #1923 introduced the
pattern via `SuppressionSyncSummary`/`runNowWithSummary()`, and #2061 applied
the same shape to the reconciliation job via `ReconciliationSummary`. Script 27
counts "owners matched". Script 28 counts contacts.

### Feature Switch Related Documentation

- [DEPLOYMENT.md — Cron Transport](DEPLOYMENT.md#cron-transport-userspice-cron-manager) — the 10-minute interval constant referenced by `cronReady()`
- [LOG_CATEGORIES.md](LOG_CATEGORIES.md) —
  `LOG_CATEGORY_VERIFICATION_CONFIG_WARNING` for logging failures,
  `LOG_CATEGORY_EMAIL_WEBHOOK` for webhook event processing
- [CLASSES.md](CLASSES.md) — `VerificationSettings` and `VerificationConfigException` class reference

## Composing and Sending Verification Emails (#1882, #1883)

The periodic verification email that requests owners confirm their car records are current is built by `CarVerificationEmailComposer`
and includes a one-click opt-out link. The link stops all registry email to the owner except account mail (password reset,
sign-in, email change). One vericode-authenticated action sets it. `CarVerificationSendService` uses the composer.
`app/admin/index.php` and `users/cron/send_verification_batch.php` both build that service, so the composer is wired to the
send path.

### Verification Email Composer

**Location:** `usersc/classes/Car/CarVerificationEmailComposer.php`

The `CarVerificationEmailComposer` class has one main public method, `compose(object $carData, object $owner, string $vericode):
array{subject, html}`, which builds the subject line and full branded HTML body. It also has the public URL builders `verifyUrl()`,
`soldUrl()`, `optOutUrl()`, and `editUrl()`. The class intentionally performs **no database access** — everything it renders comes
from the `$carData` (car row) and `$owner` (owner row) objects supplied by the caller. The one exception is `logger()`, which writes
to the logs table. The constructor is
`__construct(?EmailTemplate $template = null, ?string $imageRoot = null)` where `$imageRoot` defaults to the repo's `userimages/`
directory. Tests inject a temporary directory. `$imageRoot` sets the disk root only. The image URL always uses `ELAN_IMAGE_DIR`, so
an injected root must use the same `{root}/{carId}/` layout. The composer checks the filesystem to see whether photo files exist. This design keeps
the composer testable with fixture objects and an optional temp image directory, no framework bootstrap or database required.

The composed email includes:

- **Greeting and explanation** — why the owner is receiving this request
- **Verify, Sold, and Update buttons in one row** — confirm ownership, report the car sold, or open the car's edit page.
  Verify and Sold work from the link with no login. Update opens the login-gated edit page and carries no vericode.
- **Owner Information box** — ID, name, email, location, join date
- **Car Information box** — ID, year, type, chassis, series, variant, color, purchase/sale dates, website, and a Photos row
  (see Photos row states below)
- **Conditional "About the Chassis Number" alert** — appears only when `cars.chassis_override = 1`, explaining that the chassis was
  manually entered and may differ from factory records
- **Conditional blank-field callout** — appears when any of Color, Variant, Purchase Date, Photos (highlighted state only), or
  Website is blank. It names every blank field, highlights its row, and asks the owner to fill them in
- **Edit button** — links to the full `app/owner/cars/edit.php` form (requires login)
- **Footer block** — opt-out link (see below) and an expiry notice for the `LINK_TTL_DAYS` window

**Photos row states:**

- **Thumbnail** — the primary photo is the first listed photo whose base file is on disk. When its `-resized-300` file also
  exists, the row shows that file at 300px (absolute URL). The alt text names the car (year, "Lotus Elan", series, variant, type,
  color). A "View all N photos" link opens `app/owner/cars/details.php`. N counts the photos on disk
- **Plain "N photos on file"** — at least one listed base file is on disk, but the primary photo has no `-resized-300` file. A
  later photo is not used in its place. N counts the safe entries listed. The row is not highlighted
- **Highlighted "Not yet provided"** — no safe photo is listed, or no listed base file is readable on disk. Only this state names
  Photos in the blank-field callout

The composer logs once per email under `FileError` when the photo data has a problem. Examples are a value that is not a list,
an invalid car id, unsafe entries, or listed files missing from disk. The message holds counts and types only, never filenames
or paths. An empty value or an empty list is the normal no-photo state and logs nothing.

**Public Constants:**

- `LINK_TTL_DAYS = 60` — Lifetime of the Verify/Sold/Opt-Out links. Must equal `VERIFY_LINK_TTL_DAYS` in `app/verify/verify_car.php`.
  A unit test guards against drift, because the composer's expiry notice text promises this window

**URL Builders** (public):

- `verifyUrl(string $vericode): string` — Absolute URL to confirm ownership
- `soldUrl(string $vericode): string` — Absolute URL to report the car sold
- `optOutUrl(string $vericode): string` — Absolute URL to opt out of all registry email except account mail (see below)
- `editUrl(int $carId): string` — Absolute URL to the full car edit form

### One-Click Owner Opt-Out

Every verification email footer includes a "Stop sending me these" link that opens
`app/verify/verify_car.php?vericode=...&action=optout`. The owner needs no login to use it — the vericode is the credential, matching
the Verify/Sold pattern. The flow is entirely GET/POST-driven:

**GET (confirmation page):**

The owner clicks the opt-out link and sees a confirmation page displaying how many cars are registered to them and whether they
are already opted out. The page is read-only — clicking the link again (or revisiting the URL) always shows the confirmation card
with the same information.

**POST (suppression):**

The owner confirms and submits a POST to the same URL. The action is **owner-initiated and scoped to the account**, not individual
cars: `CarVerificationManager::setSuppressedForOwner(int $ownerId)` sets `profiles.email_opted_out = 1` and `email_opted_out_at` on the
owner's one profile row. Nothing is written to a car. Verification reads the profile, so a car that the owner registers later is also
excluded. The opt-out is set also when the owner has `email_blocked` or `email_bounced`, so it stays after an admin clears those flags.
A repeat POST finds the opt-out already set, writes nothing, and redirects identically.

One flag-change `logs` row (source `owner`) is written when the opt-out changes from 0 to 1. The profile write and the `logs` row commit in one
transaction. A database failure rolls back the whole operation. An owner with no `profiles` row gets the failure page, and nothing is written.

The GET page reads `profiles.email_opted_out` only. A visitor sees the same page whether or not the owner has `email_blocked` or
`email_bounced`, so the page does not reveal the delivery state of the address.

The POST redirects via 303 (See Other) to the confirmation page (GET), which then displays the updated suppression state. A repeat
visit always succeeds silently.

**Authentication:** No CSRF token is required or present (see `app/verify/verify_car.php`'s file header for the full rationale).
The vericode is the unguessable credential; session-less CSRF tokens would add no value while breaking legitimate email links.

**Logging:** A successful opt-out writes the flag-change `logs` row described in
[Flag-change audit rows](#flag-change-audit-rows). Failures (a DB error while counting cars, or during the opt-out transaction) are logged under
`LogCategories::LOG_CATEGORY_DATABASE_ERROR` before `verify_car.php` renders the post-authentication failure page
(`renderActionFailed()`), which states plainly that the write did not complete — deliberately not the generic
"expired or invalid link" copy, since the vericode has already authenticated by this point.

### Brevo Link Rewriting

Brevo rewrites every http(s) link in a transactional email through its click-tracking redirect domain. This applies to
the Verify, Sold, Update, Opt-Out, and edit CTA links in the verification email, and to the http(s) links in the auth emails. It
is not configurable. Brevo has no per-link exclusion for transactional email: no CSS class, tag, or API parameter
turns tracking off for one link (confirmed during #2147).

Rule for templates: **do not print a raw URL as body text.** The reader sees the rewritten tracking URL, which looks
like a phishing link. Give each action link a text label, never the URL. Use an `EmailTemplate::createButton()` or
`createButtonRow()` button for a primary action. A secondary link, such as the verification email's Opt-Out link, can
be a plain `<a>` with a text label. If a template needs a fallback for a button that does not work, give a `mailto:`
contact hint built from `getFeedbackEmail()`. A `mailto:` link is not an http(s) link, so Brevo is not expected to
rewrite it (not yet confirmed in a live send). The auth email templates in `usersc/views/` use this pattern.

**Brevo click counts do not show owner clicks on verification email.** Outlook Safe Links opens the links of a message
to scan them. On 2026-10-22 (#2088), it opened the Verify, Sold, and Opt-Out links of a verification email 3 minutes
after delivery. Brevo logged 3 Clicked events. No car or owner data changed: a GET to `verify_car.php` never changes
it. Only a POST from a button on the landing page does. So a Clicked event on a verification email does not show that
the owner clicked. To see what an owner did, use the `cars_hist` rows with operation `VERIFIED` or `VERIFIED SOLD`,
and the owner's `profiles.email_opted_out` flag.

**Template-variable workaround: tested, does not work.** Some Brevo users report that supplying the URL via a
template variable (`href="{{ params.link }}"` instead of a literal `href="https://..."`) sometimes escapes
rewriting. Tested 2026-09-22 via a direct `POST /v3/smtp/email` send (`params: {link: <url>}`, `htmlContent`
containing both a literal-href control link and an `href="{{ params.link }}"` link) from test.elanregistry.org to a
real Gmail-hosted inbox. Result: **both links were rewritten** to Brevo's click-tracking redirect domain
(`*.r.af.d.sendibt2.com/tr/cl/...`) — no difference in behavior between the literal and template-variable forms on
this account/plan. Confirms the exclusion is not achievable via this route either; do not attempt it again without a
new reason to expect different behavior (e.g. a plan/setting change on Brevo's side).

**If per-message tracking-off becomes a hard requirement.** Research from #2151 (prices as of 2026-09-23, volume
about 150–250 emails a month). Revisit only if a security reviewer objects to Brevo-rewritten links in
security-sensitive emails, Brevo becomes unsuitable for another reason, or a feature needs a link that Brevo must not
track.

| Provider | Tracking-off | Cost at our volume | Migration size |
| --- | --- | --- | --- |
| Postmark | `TrackLinks: "None"` per message | About $15/month (no free tier) | Small. Flat JSON API and flat webhooks like Brevo's. `Metadata` replaces Brevo tags. |
| Amazon SES | Off by default | About $0.03/month | Large. AWS SDK dependency, SNS for events, sandbox exit, rewrite of `BrevoSuppressionSyncJob` and `BrevoEventReconciliationJob`, new DKIM and SPF records. |
| SendGrid, Mailgun | Per message | No useful free tier | Ruled out. No cost advantage over Postmark or SES. |

A switch touches `usersc/plugins/sendinblue/functions.php` (or its #2186 replacement), `BrevoWebhookEventProcessor`,
`BrevoSuppressionSyncJob` and `BrevoEventReconciliationJob`.

---

## Verifying Email Delivery

### Brevo Dashboard

Log in to Brevo and navigate to Transactional → Email to view:

- **Real Time:** Live feed of all outbound emails with delivery status
- **Statistics:** Delivery rates, bounces, complaints, and trends
- **Logs:** Searchable history of all sent messages with timestamps and recipient details

### Application Logs

In the registry admin panel:

1. Go to Admin → Logs
2. Filter by log category `sendinblue`
3. View all plugin-level send attempts, errors, and exceptions

Logs include timestamps, recipient addresses, and any API error messages returned by Brevo.

## Brevo Webhooks — Verified Behaviour (#1871)

Observed live on 2026-09-03 against `test.elanregistry.org` (A2 Hosting, LiteSpeed,
behind Cloudflare) with spike tooling. #2650 removed that tooling. Git history
before #2650 holds it under `scripts/spike-1871/`. Every fact below comes from
a captured request, not from Brevo's documentation. Design the bounce-detection
endpoint (#1887) against this section. If Brevo's documentation disagrees with
this section, this section wins until a new capture verifies it again.

### Transport

| Question | Observed |
| --- | --- |
| Auth header (UI "Token" / API `auth.type: "bearer"`) | `Authorization: Bearer <token>` |
| `$_SERVER` key on A2/LiteSpeed via Cloudflare | `HTTP_AUTHORIZATION` — present with no `.htaccess` change; also visible in `getallheaders()` |
| `Server::get('HTTP_AUTHORIZATION')` | Returns the value intact (verified via CLI 2026-09-03): `KEY_MAP` is a per-key sanitiser table with a plain-string fall-through, not an allowlist. No project-owned header reader is needed |
| `batched` | `false` — one event per POST; body is always a JSON **object**, never a list |
| `REMOTE_ADDR` | A Brevo egress IP, not a Cloudflare edge IP (the host evidently restores the client IP, mechanism not inspected), so `$remote_addr` is usable for allowlisting |
| Brevo source IPs seen | `172.246.241.0`, `.64`, `.128`, `.192` — evenly spaced, so a larger block; allowlist Brevo's published ranges, not these four |
| User-Agent (live) | `Brevo-webhook/2.0 (+https://developers.brevo.com/docs/how-to-use-webhooks)` |
| Custom headers | `X-Mailin-*` arrive as `HTTP_X_MAILIN_*` (only if configured under "Add object") |
| Latency | `request` + `delivered`/bounce within 2–4 s of the API send; `spam` ~10 s after the recipient reported junk |
| Replay | None — events emitted while no webhook existed are lost |

The webhook UI ("Plugins & Integrations → Webhooks → Outbound") has no header-name
field and no batched toggle; its per-event **Send test request** goes through a
different backend (`User-Agent: Brevo/1.0`, lowercase `bearer`, 2020-era sample
payloads with `template_id`/`X-Mailin-custom`). Use it only to check reachability,
never as a payload reference.

### Payload

Live `event` values are **snake_case** even though the subscription enum is camelCase
(`hardBounce`, `softBounce`, `invalid`, `proxyOpen`, `request`, `click`, …).

| Observed `event` | Trigger | `tags` | `reason` | Extra fields |
| --- | --- | --- | --- | --- |
| `request` | every accepted send ("Sent") | yes | `"sent"` | `mirror_link`, `sending_ip` |
| `delivered` | Gmail, Outlook.com | yes | `"sent"` | `sending_ip`, `uuid` |
| `hard_bounce` | Mailtrap `bounce+550+…` — real SMTP attempt | yes | `"550 no such user 1871b"` (remote SMTP text) | `sending_ip`, `uuid` |
| `soft_bounce` | Mailtrap `bounce+451+…` — real SMTP attempt | yes | `"451 mailbox full"` | `sending_ip`, `uuid` |
| `blocked` | second send to an address Brevo has already hard-bounced | yes | `"blocked : due to blacklist user"` | `uuid` (no `sending_ip`) |
| `spam` | Outlook.com "Report → Junk" (Microsoft JMRP) | yes | **absent** | `uuid` |
| `unique_opened` | recipient's client fetched the pixel | yes | absent | `user_agent`, `device_used`, `link`, `contact_id`; `sending_ip` holds the **opener's** IP |

Fields on every live event: `id` (the webhook id, not a message id), `email`,
`message-id` **including angle brackets** (`<2026…@smtp-relay.mailin.fr>` — exactly the
`messageId` the send API returned), `event`, `date` (local time, no zone), `ts`,
`ts_event`, `ts_epoch` (ms), `subject`, `sender_email`, `tags` (array) **and** `tag`
(the same list JSON-encoded as a string). Match on `message-id` verbatim; filter on
the `tags` array.

Brevo's Transactional → Logs export labels the same events `Sent`, `Delivered`,
`Hard bounce`, `Soft bounce`, `Blocked`, `Complaint` (= `spam`) and `First opening`
(= `unique_opened`); the export confirmed every webhook event above one-for-one,
including the first-send `Hard bounce` → second-send `Blocked` sequence.

Not observed live: `invalid_email`, `deferred`, `error`, `unsubscribed`, `click`,
`proxy_open`, `unique_proxy_open`, `opened`. Their names above come from the test
requests and the docs; treat them as unverified.

### Fixtures

- **Hard bounce:** `bounce+550+<free text>@inbox.mailtrap.io` — `inbox.mailtrap.io`
  publishes a public MX, so Brevo delivers and gets the emulated 550. The local part
  must be lower-case; the text after the code is free and is echoed in `reason`.
- **Soft bounce:** `bounce+451+mailbox+full@inbox.mailtrap.io`.
- **Suppression:** after one hard bounce Brevo suppresses the address; later sends to
  it emit `blocked` immediately, never a second `hard_bounce`. To observe
  `hard_bounce` again, vary the local part (`…+1871b@…`, `…+1871c@…`).
- **Suppression list is queryable and reversible:** `GET /v3/smtp/blockedContacts` lists
  every suppressed address with `blockedAt` and a `reason.code` (`hardBounce`,
  `contactFlaggedAsSpam`, `unsubscribedViaEmail`). On 2026-09-03 the account held 9
  entries dating back to
  2025-12 — historical bounce evidence that predates any webhook (see #1922). A spam
  report suppresses the complainant's address the same way a hard bounce does, but scoped
  to the sender identity (`From sender: registrar@elanregistry.org`), whereas a hard bounce
  blocks for **all** senders. The same list is visible in the UI under Transactional →
  Settings → Blocked contacts (exportable as CSV). Brevo
  documents `DELETE /v3/smtp/blockedContacts/{email}` and Transactional → Settings →
  Blocked contacts in the UI for releasing an address; neither was exercised in the spike.
- **Spam:** Mailtrap cannot emulate complaints and iCloud/Gmail have no feedback loop.
  A free Outlook.com mailbox works: move the message to Inbox, then **Report → Junk**;
  Brevo receives the JMRP report within seconds — and immediately suppresses that mailbox
  for all `registrar@` mail, so unblock it in Brevo (Blocked contacts) after the test or it
  stops receiving anything. Outlook.com also auto-junked the
  first message from `registrar@elanregistry.org` on arrival — a sender-reputation
  signal separate from the webhook question.
- **Opens:** Apple Mail on a Mac fetched the tracking pixel immediately on message
  arrival, producing `unique_opened` with the reader's home IP in `sending_ip`. Opens
  therefore measure client behaviour, not human attention; do not use them as a
  liveness signal.
- **Fixture account (test DB only, created 2026-09-03):** user id **93**, owner email
  `bounce+550+no+such+user+here@inbox.mailtrap.io` (already suppressed by Brevo → every send
  yields `blocked`), car id **15**, chassis `TEST-1871-BOUNCE`. Does not exist on prod.

### Design deltas carried to #1887

1. Event names: snake_case (`hard_bounce`, `soft_bounce`, `invalid_email`), not the
   camelCase subscription names.
2. Header: `Server::get('HTTP_AUTHORIZATION')` works as-is (string sanitisation only);
   no `.htaccess` change and no project-owned reader required.
3. Body: single object per request; `batched` is `false` and there is no UI to change it.
4. `blocked` is the steady-state event for a suppressed address; treat it as a
   confirmed bounce, not an error.
5. `spam` carries no `reason`. `tags` is present on every event, so the tag test of
   the unmatched recipient counter works for all of them. Since #2359, no path
   filters events by tag.
6. `message-id` arrives with angle brackets — store the send API's `messageId` verbatim.

## Sender Reputation (#1922)

Investigated 2026-09-03 through 2026-09-14 after a transactional test message
from `registrar@elanregistry.org`, sent via Brevo's shared relay, was
auto-classified as Junk on arrival in a fresh Outlook.com mailbox — before any
recipient action. v2.30.x sends verification email to every owner in a
cohort, so a whole slice of Microsoft-domain recipients silently never seeing
the request (and their "no response" being read as evidence of anything)
motivated closing this out before the first live send.

### Authentication (SPF/DKIM/DMARC) — confirmed passing

**Root cause found and fixed:** the SPF record for `elanregistry.org` was
missing `include:spf.brevo.com`, so Brevo's shared sending IPs were not
authorized — the likely cause of the Outlook.com junk classification.

Fix applied directly in Cloudflare's dashboard:

```text
v=spf1 +ip4:106.0.62.78 +include:spf.a2hosting.com include:spf.brevo.com ~all
```

Confirmed live via `dig` against both 1.1.1.1 and 8.8.8.8 (2026-09-13).

**DKIM** was already correctly configured; confirmed working via the
selectors:

- `brevo1._domainkey.elanregistry.org` → `b1.elanregistry-org.dkim.brevo.com`
- `brevo2._domainkey.elanregistry.org` → `b2.elanregistry-org.dkim.brevo.com`

**DMARC** is `p=quarantine`, reporting to Cloudflare and Brevo. Cloudflare's
DMARC Management report (30-day window, 2026-09-13): 100% DMARC pass (12/12),
100% DKIM aligned, 0% SPF aligned. The 0% SPF alignment is expected on
Brevo's shared-IP plan — Brevo's envelope-from/Return-Path stays on their own
domain unless a dedicated IP ($251/yr) or their branded-subdomain option is
purchased — and does not block DMARC, since DKIM alignment alone satisfies
it. Not pursued further; the cost isn't justified by the marginal gain.

**BIMI** was investigated as a side item: the DNS prerequisites (DMARC
quarantine/reject) are already met, but displaying the logo in Gmail/Yahoo
requires a Verified Mark Certificate, which in turn requires a registered
trademark plus roughly $1,300–1,500/yr. Not pursued — there's no branding
goal that changes that cost/benefit call today.

**DNS caveat:** Terraform-managed DNS for this domain
(`~/Developer/Web/Cloudflare`) is abandoned and does not reflect current
records — the SPF fix above was applied directly in Cloudflare's dashboard.
Treat Cloudflare's dashboard as the sole source of truth for this domain's
DNS going forward; do not consult or trust the Terraform state/tfvars here.

### Microsoft SNDS / JMRP enrollment — not independently checkable

Brevo's shared-IP plan does not expose per-customer SNDS (Smart Network Data
Services) or JMRP (Junk Mail Reporting Program) enrollment status to
individual senders — Brevo manages IP reputation and the Microsoft
relationship at the platform level for everyone on the shared pool. There is
no dashboard or API on our side that would show this. The operative signal
for our own sending is Brevo's own domain/IP reputation status (Senders,
Domains & Dedicated IPs) plus the inbox-placement re-test below, not direct
SNDS/JMRP visibility.

### `admin@elanregistry.org` hard-bounce — historical, not a live reference

Brevo's suppression list (`GET /v3/smtp/blockedContacts`) includes a
`hardBounce` entry for `admin@elanregistry.org` dating back to 2025-12 (see
the Fixtures section above). A repo-wide search found no place where
`admin@elanregistry.org` is used as a live From/Reply-To sender identity —
the only occurrences are in unit test fixture data
(`tests/bootstrap-unit.php`, `tests/unit/system/LogCategoriesUsageTest.php`),
and the latter's own test explicitly guards against
`_email_template_verify_new.php` hardcoding this address as a sender, citing
a prior fix in #368. The actual sender identity in use today is
`registrar@elanregistry.org` (see `getAdminEmails()` /
`getFeedbackEmail()` in `usersc/includes/custom_functions.php`, and
`ADMIN_EMAILS`/`FEEDBACK_EMAIL` in `.env.example`). Conclusion: the 2025-12
bounce predates the #368 fix or was a one-off manual send outside the
codebase; there is no current code path to change.

### Verified outcome

A fresh Outlook.com/Hotmail/Live mailbox received a re-sent transactional
test message in the Inbox, not Junk, on 2026-09-14 — confirmed after the SPF
fix above. This was the hard gate for the v2.30.3 send pipeline and has
passed.

## Updating the Plugin

No automated check finds a newer plugin version. Before an update, compare
the installed version with the upstream version. The `<version>` element in
`usersc/plugins/sendinblue/info.xml` records the installed version. The
upstream UserSpice plugin repository (`mudmin/usplugins`) and Spice Shaker show
the newest version. Plugin files under `usersc/plugins/sendinblue/`
are gitignored, so git shows no diff to review. You replace the files by
hand, one time in each environment (local dev, test, prod).

1. **Back up the current plugin directory** before updating:

   ```bash
   cp -r usersc/plugins/sendinblue usersc/plugins/sendinblue_backup_$(date +%Y%m%d)
   ```

   (`.gitignore` already excludes `sendinblue_backup_*/` directories.)

2. **Apply the update via Spice Shaker:** Admin → Spice Shaker → Installed
   Plugins → Update. Repeat on each environment being updated — updating one
   environment does not affect the others.

3. **Check for dependency changes:** diff `usersc/plugins/sendinblue/composer.json`
   and `composer.lock` against the backup. If they changed, run
   `composer install` inside `usersc/plugins/sendinblue/` to regenerate
   `vendor/`. Watch for a bumped `getbrevo/brevo-php` constraint that could
   conflict with PHP 8.2 or the root project's dependencies.

4. **Re-verify the `email()` override behavior** documented above still
   holds. In particular, check that `$opts['tags']` still reaches Brevo and
   that "Tag untagged mail" is still "Calling file name". Run the plugin's
   pending migrations on its plugin page. Diff the new
   `override.php`/`functions.php` against the backup if anything seems off.

5. **Smoke test before promoting to the next environment:** Admin → Plugins
   → Brevo Sendinblue → Test Email, and a full password-reset flow (the
   most common `email()` override call path in the app).

## Troubleshooting

### Emails Not Sending

Check the UserSpice logs (category `sendinblue`) for the API error message returned by Brevo.

**Common causes:**

- **Invalid or expired API key:** Generate a new API key in Brevo (My Profile → Settings → SMTP & API) and update the plugin configuration.
- **Domain not verified:** Check Brevo's domain status
  (My Profile → Settings → Senders/Domains/IP → Domains).
  Click Check Configuration again. DNS propagation may take time.
- **Sender email not verified:** Ensure the sender email address matches a verified sender in Brevo (My Profile → Settings → Senders/Domains/IP → Senders).

### Brevo IP Whitelist

Brevo enables an IP whitelist by default. If API calls fail with authorization errors on a new server:

1. Log in to Brevo
2. Go to My Profile → Settings → Security
3. Check IP Security settings
4. Add the server IP to the whitelist or disable the whitelist

A2 Hosting is on the allowlist as 106.0.62.0/24. Brevo added it automatically
on 2026-01-06. A blocked IP returns 401, not 429.

### Brevo rate limit on the event report (429)

`GET /smtp/statistics/events` allows 5 requests in a window of 60
seconds. The response headers show the state: `x-sib-ratelimit-limit`,
`x-sib-ratelimit-remaining`, and `x-sib-ratelimit-reset` (seconds until the
window resets). The reconciliation job sends 7 requests for each run, one for
each event type. `BrevoEventReconciliationClient` waits 12 seconds between
requests, so a run takes about 72 seconds. On a 429 it waits for the reset
(up to 65 seconds) and retries once (#2834). Other jobs and sites that use the
same Brevo API key share the quota. If the log
shows "poll FAILED" with code 429, the retry also failed. Check whether
another process uses the same Brevo account at the same time.

### "Forgot Password" Link Hidden on Login Page

The sign-in page hides the Forgot Password link in each of these conditions:

- The login in the UserSpice `email` settings is blank or `yourEmail@gmail.com`.
- The password in the UserSpice `email` settings is `1234`.
- Passwords are disabled.

The "Trouble signing in?" help text, which a failed sign-in shows (#2831), is hidden under the
same conditions. See `$showForgot` in `usersc/login.php`.

The Brevo override does not change these conditions. When the override is active and the
placeholder values remain, the plugin configuration page shows a warning. Brevo still delivers
email, but the link stays hidden until you change the values.

### Domain Verification Fails

After adding DNS records to your registrar:

1. Wait 5–15 minutes for DNS propagation
2. Return to Brevo and click Check Configuration again
3. If verification still fails, use a DNS lookup tool (e.g., `dig`, `nslookup`) to confirm
   the records are published:

   ```bash
   dig elanregistry.org TXT
   dig _dkim.elanregistry.org TXT
   ```

4. Verify the record values match exactly what Brevo expects

## Developer Reference

### EmailTemplate Class

The `EmailTemplate` class provides a consistent, branded HTML email wrapper for all transactional emails.
Use it to compose structured emails with detail rows, message blocks, action buttons, and responsive
layouts that render correctly in all email clients. The class handles all HTML escaping internally
according to per-method contracts documented below.

**Location:** `usersc/classes/EmailTemplate.php`

**Escaping Contract (per method):**

| Method | Escapes | Notes |
| --- | --- | --- |
| `render()` | Footer text only | `$subject` and `$subtitle` are escaped in the template; `$content` is trusted HTML |
| `createMessageBox()` | Title only | `$title` is escaped; `$content` is trusted HTML (pre-composed by caller) |
| `createDetailRow()` | Both `$label` and `$value` | Always escapes both parameters; `$highlighted` flag affects styling only |
| `createRawDetailRow()` | Label only | `$label` is escaped; `$trustedHtml` is NOT escaped (caller-trusted) |
| `createMessageContent()` | Text | Escapes `$text`; intended for raw user-supplied text inside message boxes |
| `createButton()` | Both `$text` and `$url` | Escapes both parameters before embedding in href and link text |
| `createButtonRow()` | All button labels and URLs | Escapes `label` and `url` in each button entry |

**Security:** Methods with "Raw" in the name (`createRawDetailRow()`) bypass escaping for their value
parameter by design. Use these only for trusted content you control (composed HTML, internal links,
image tags). Never pass raw user input into a `$trustedHtml` or `$content` parameter—the caller is
entirely responsible for escaping user-supplied data before inclusion.

**Example:** A composed transfer notification email.

```php
$et = new EmailTemplate();

// Car details (safe, escaped via createDetailRow)
$carInfo = $et->createDetailRow('Year', $car->year) .
           $et->createDetailRow('Chassis', $car->chassis, true);  // highlighted

// Transfer request comments (safe, escaped via createMessageContent)
$comments = $et->createMessageContent($userInput->comments);

// Action buttons side by side
$actions = $et->createButtonRow([
    ['label' => 'Approve Transfer', 'url' => $approveUrl, 'style' => 'success'],
    ['label' => 'Deny Request', 'url' => $denyUrl, 'style' => 'danger'],
]);

// Composed HTML with message boxes
$content = $et->createMessageBox('Car Information', $carInfo) .
           $et->createMessageBox('Requester Comments', $comments) .
           $et->createRawDetailRow('View Online', '<a href="' . htmlspecialchars($linkUrl) . '">View in Registry</a>') .
           $actions;

// Render complete email
$html = $et->render('Transfer Request', 'New ownership request pending review', $content);
email($adminEmail, 'New Transfer Request', $html);
```

### sendinblue() Function

The plugin provides the `sendinblue()` function, which is called by the overridden `email()` function.

**Signature:**

```php
// Effective signature (implementation in usersc/plugins/sendinblue/functions.php lacks type hints)
sendinblue($to, $subject, $body, $to_name = "", $options = []): bool
```

**Parameters:**

| Parameter | Type | Description |
| --- | --- | --- |
| `$to` | string | Recipient email address (required) |
| `$subject` | string | Email subject line (required) |
| `$body` | string | HTML email body (required) |
| `$to_name` | string | Recipient display name (optional) |
| `$options` | array | Per-send overrides and attachments (optional) |

**Returns:** `true` on success, `false` on any failure (API error, missing required fields, invalid email address, etc.).

### $options Array Keys

These keys apply when calling `sendinblue()` directly. See [Calling via
email()](#calling-via-email) below for the different key names used through
the override.

| Key | Type | Description |
| --- | --- | --- |
| `from` | string | Override sender email address |
| `from_name` | string | Override sender display name |
| `reply` | string | Override reply-to email address |
| `reply_name` | string | Override reply-to display name. The `email()` override forwards it. |
| `template` | int | Brevo template ID for templated emails |
| `params` | array | Template variable substitutions (key => value pairs) |
| `attachments` | array | Array of `['content' => base64string, 'name' => 'filename.pdf']` |
| `tags` | string or array | Brevo tags for the message. Explicit tags win over the "Tag untagged mail" setting. See [Mail Tags](#mail-tags). |

### Recommended Calling Pattern

Always check the return value and log failures:

```php
$result = email($to, $subject, $body);
if ($result !== true) {
    $safeLog = preg_replace('/[\r\n\t]/', '', $to);
    logger($user->data()->id, LogCategories::LOG_CATEGORY_EMAIL_ERROR,
        "Email SEND FAILED to {$safeLog}");
}
```

### Calling via email()

Most application code calls `email()` rather than `sendinblue()` directly. The `override.php`
shim translates UserSpice's `email()` option keys to Brevo option keys:

| `email()` option key | Maps to `sendinblue()` key |
| --- | --- |
| `email` | `from` |
| `name` | `from_name` |
| `replyTo` | `reply` |
| `reply_name` | `reply_name` |
| `altBody` | `textContent` |
| `tags` | `tags` |

The fifth argument of `email()` is a file path. The override reads the file and
sends it as an attachment named with the file's base name. It drops an
unreadable file and still sends the message.

Example using `email()`:

```php
$opts = [
    'email'   => 'registrar@elanregistry.org',
    'name'    => 'Registry Registrar',
    'replyTo' => 'support@elanregistry.org',
];
email($to, $subject, $body, $opts);
```

### Overriding Sender or Reply-To (sendinblue() directly)

When calling `sendinblue()` directly, use its native keys:

```php
$options = [
    'from'       => 'registrar@elanregistry.org',
    'from_name'  => 'Registry Registrar',
    'reply'      => 'support@elanregistry.org',
    'reply_name' => 'Registry Support',
];
sendinblue($to, $subject, $body, '', $options);
```

### Sending Templated Emails

If you have a Brevo template configured, use the `template` and `params` keys. `sendinblue()`
always requires a non-empty `$body` regardless of whether a template is used (a legacy
unconditional guard) — pass a placeholder string when the template supplies all content:

```php
$options = [
    'template' => 42,  // Brevo template ID
    'params'   => [
        'car_year'   => 1973,
        'car_model'  => 'Lotus Elan S4',
        'owner_name' => 'John Doe',
    ],
];

sendinblue('owner@example.com', 'Your Car Registration', '(template)', '', $options);
```

### Sending Attachments

The `email()` override does not forward the `attachments` key. It accepts a file
path as its fifth argument instead. To send base64 content, use `sendinblue()`
directly:

```php
$attachmentContent = base64_encode(file_get_contents('/path/to/receipt.pdf'));

$options = [
    'attachments' => [
        [
            'content' => $attachmentContent,
            'name'    => 'receipt.pdf',
        ],
    ],
];

sendinblue($to, 'Your Receipt', $body, '', $options);
```

### Admin Email Recipients

Registry notification emails are sent to one or more admin addresses configured in the database.
Use `getAdminEmails()` from `usersc/includes/custom_functions.php` to retrieve them:

```php
$adminEmails = array_map('trim', explode(',', getAdminEmails()));
foreach ($adminEmails as $adminEmail) {
    $result = email($adminEmail, $subject, $body);
    if ($result !== true) {
        logger(0, LogCategories::LOG_CATEGORY_EMAIL_ERROR, "Admin alert failed to: {$adminEmail}");
    }
}
```

Admin addresses are managed at Admin → Settings → Admin Emails. The default is `registrar@elanregistry.org`.

## Related Documentation

- [CLASSES.md](CLASSES.md) — EmailTemplate class for branded HTML email wrappers
- [Email Colors (design-system.php)](../../app/admin/design-system.php) — Email token → hex mapping and template structure (admin only)
- [ADR-012: Adopt Brevo for Transactional Email Delivery](adr/ADR-012-adopt-brevo-for-transactional-email-delivery.md) — Architecture decision record
- [DATABASE.md](DATABASE.md) — Database schema reference (includes `plg_sendinblue` table)
