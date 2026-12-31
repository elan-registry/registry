# Brevo Webhook Configuration

How to register the Brevo webhook in the Brevo dashboard, one webhook for each
environment. This document owns the registration steps and the event list. For
payload and transport behavior, see
[EMAIL_SYSTEM.md, "Brevo Webhooks — Verified Behaviour"](EMAIL_SYSTEM.md#brevo-webhooks--verified-behaviour-1871).

## Before you start

1. Make a new token: `openssl rand -hex 32`. Test and production use different
   values.
2. Set `BREVO_WEBHOOK_TOKEN` to the value in the `.env` of that environment. See
   [ENVIRONMENT.md](ENVIRONMENT.md#brevo-webhook-authentication).
3. In the webhook list, delete any old webhook for the same URL. If you keep it,
   Brevo sends each event two times.

## Where

In the Brevo dashboard, open **Plugins & Integrations → Webhooks**. The page has
two tabs: **Outbound webhook** and **Inbound webhook**. Registry uses
**Outbound** (Brevo → our endpoint). **Inbound** requires a Pro plan and is not
used by the Registry.

Click **Add webhook** → choose **Outbound webhook** → **Continue**. This
starts a 3-step wizard: **Create outbound webhook → Endpoint → Actions**.

![Webhooks tab under Plugins & Integrations](images/brevo-webhook/webhooks-tab.png)

## Step 1 — Create outbound webhook

- **Name**: identify the environment in the name, e.g. `1871 spike - test env`.
  Brevo has no separate environment field — the name is the only way to tell
  test and prod webhooks apart in the list view. Use a real name like
  `Registry bounce webhook - test` / `- prod`, not the spike's placeholder.

![Step 1 — Create outbound webhook, name field](images/brevo-webhook/step1-create-outbound-webhook.png)

## Step 2 — Endpoint

- **URL**: the webhook receiver (#1887) on that environment, exactly:
  `https://test.elanregistry.org/app/api/webhooks/brevo.php` for test, and
  `https://elanregistry.org/app/api/webhooks/brevo.php` for production.
- **Authentication method**: **Token**. This is the only option we use —
  Brevo has no HMAC/signing option (see EMAIL_SYSTEM.md).
- **Token**: a secret string Brevo sends back on every call. Generate a long
  random value per environment (test and prod must use different tokens).
  Brevo transmits it as `Authorization: Bearer <token>` — confirmed arriving
  intact as `$_SERVER['HTTP_AUTHORIZATION']` on our host (A2/LiteSpeed +
  Cloudflare), no `.htaccess` change needed.
- **Add object**: optional extra custom headers (arrive as `HTTP_X_MAILIN_*`
  if the object name starts `X-Mailin-`). Not used in the spike.

![Step 2 — Endpoint, URL and token fields (token value and URL query string redacted)](images/brevo-webhook/step2-endpoint.png)

## Step 3 — Actions (event selection)

- **Event category**: select **Transactional email** — the category the
  Registry's verification/notification mail falls under. (Other categories in
  the picker — Marketing email, Marketing sms, Transactional sms, WhatsApp,
  Loyalty, Push, Cohort, Deals, Meetings, Conversations, Website, Phone,
  Coupon — are all irrelevant to this integration.)
- **Events**: when you pick the category, Brevo turns on every event under
  Transactional email. Turn on only the 7 delivery events below, and turn the
  others off with the toggle in each row. The receiver accepts only delivery
  events (#2359). The "Payload name" column shows the `event` value that
  Brevo sends for each row. The receiver accepts the names in
  `DELIVERY_EVENTS` in
  [BrevoWebhookEventProcessor.php](../../usersc/classes/Car/BrevoWebhookEventProcessor.php).
  That list also holds `invalid_email`, a second name that Brevo may send for
  **Invalid**. No live traffic has shown which of the two names Brevo sends.

  | Event | Payload name | Setting |
  | --- | --- | --- |
  | Delivered | `delivered` | On — confirms delivery |
  | Soft bounced | `soft_bounce` | On — temporary failure |
  | Hard bounced | `hard_bounce` | On — permanent failure, drives bounce handling |
  | Blocked | `blocked` | On — suppression-list hit (see the suppression list note below) |
  | Invalid | `invalid` or `invalid_email` | On — address not valid |
  | Complaint | `spam` | On — recipient marked the mail as spam |
  | Unsubscribed | `unsubscribed` | On |
  | Opened / Unique opened / First opening | — | Off — each open writes one `logs` row, and opens are unreliable (Apple Mail Privacy Protection, Gmail image proxy; see EMAIL_SYSTEM.md) |
  | Clicked | — | Off |
  | Sent / Loaded by proxy / Error / Deferred | — | Off — not used |

- Click **Activate webhook** to finish.

The screenshot below is from the spike, with all toggles on. Do not copy its
event settings.

![Step 3 — Actions, Transactional email events (spike screenshot, all toggles on)](images/brevo-webhook/step3-actions-events.png)

## Testing a configured webhook

Each event row has a **⋮** (kebab) menu with **Send test request**:

![Send test request option in an event row's kebab menu](images/brevo-webhook/send-test-request-menu.png)

This goes through a *different* backend than live events — confirmed in the spike to
use `User-Agent: Brevo/1.0` (lowercase `bearer`, not `Bearer`), 2020-era
sample payloads with fields (`template_id`, `X-Mailin-custom`) that don't
appear on live traffic. **Use it only to confirm the URL is reachable and the
token round-trips — never as a payload reference for endpoint development.**
Build against the field tables in
[EMAIL_SYSTEM.md § Brevo Webhooks — Verified Behaviour (#1871)](EMAIL_SYSTEM.md#brevo-webhooks--verified-behaviour-1871).
They come from live captured requests. The unit tests
[BrevoWebhookEventProcessorTest.php](../../tests/unit/cars/services/BrevoWebhookEventProcessorTest.php)
and
[EmailEventApplierTest.php](../../tests/unit/cars/services/EmailEventApplierTest.php)
show the fields that the receiver reads. #2650 removed the capture tools.
Git history before #2650 holds them.

## Per-environment setup

Brevo is a single account shared across environments — there's no built-in
test/prod separation. Brevo sends each event to every webhook. So:

- **Keep the test webhook disabled.** Enable it only for an email test on test,
  and disable it again after the test. The production webhook stays enabled.
- Create **two separate outbound webhooks**, one per environment, each with
  its own endpoint URL and its own token.
- Name them so they're distinguishable in the webhook list (Brevo shows the name
  and the URL, no environment tag).
- Brevo's plan supports up to 40 outbound webhooks (marketing + transactional
  combined) — two is nowhere near the limit.

## After you register

1. Open the new webhook in the list. Compare its URL with the URL above,
   character for character.
2. Check that only the delivery events are on. No open or click event may stay
   on.
3. Wait for one real event. Check that it creates an `er_email_events` row.

Brevo has no setting that turns off click tracking for transactional email. See
[Brevo Link Rewriting](EMAIL_SYSTEM.md#brevo-link-rewriting).

Nobody has run this dashboard procedure for production. The production webhook
was registered on 2026-10-28 with a script that #2650 removed.

## Related

- Suppression list: Brevo maintains an account-level transactional suppression
  list (`GET /v3/smtp/blockedContacts`) independently of the webhook. Contacts
  on this list do not generate a `Blocked` event on a later send unless an
  operator adds them again. See issue #1888 for Registry integration details.
- **Verification switch scope** (#2090, #2359): the site-wide verification
  switch stops only the verification send batch (`send_verification_batch`).
  The webhook, the reconciliation job, the suppression sync and the retention
  prune write delivery events and flags while the switch is off. To stop all
  event writes in an incident, see
  [EMAIL_SYSTEM.md § Stop Event Writes in an Incident](EMAIL_SYSTEM.md#stop-event-writes-in-an-incident).
- [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md) —
  payload shapes, source IP ranges, and everything observed about how events
  actually arrive.
