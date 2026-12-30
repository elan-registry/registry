# Elan Registry — System Overview

What the registry does, who it does it for, and which parts of it are not what
they appear. This is the feature-level map that sits above the implementation
docs: read this first, then follow the links for detail.

**Scope note.** The registry has been developed since 2003 and, until this
document, had no feature-level documentation — only code, ADRs recording
*implementation* decisions, and a six-bullet feature list in the README. This
overview was therefore reconstructed by reading the code, not by summarising
existing documents. Where a behaviour could not be verified in code it is
marked **unverified**; where the shipped behaviour differs from what other
documents claim, the code is treated as authoritative and the discrepancy is
called out.

---

## Contents

- [1. What the registry is](#1-what-the-registry-is)
- [2. Who uses it](#2-who-uses-it)
- [3. Capabilities](#3-capabilities)
  - [3.1. Public — no account needed](#31-public--no-account-needed)
  - [3.2. Owner — logged in](#32-owner--logged-in)
  - [3.3. Editor and administrator](#33-editor-and-administrator)
  - [3.4. System — runs without a person](#34-system--runs-without-a-person)
- [4. How the capabilities connect](#4-how-the-capabilities-connect)
- [5. Privacy and data protection](#5-privacy-and-data-protection)
- [6. What is deliberately not built](#6-what-is-deliberately-not-built)
- [7. What is built but broken or incomplete](#7-what-is-built-but-broken-or-incomplete)
- [8. Where to read more](#8-where-to-read-more)

---

## 1. What the registry is

The Lotus Elan Registry is a public record of surviving Lotus Elan and Elan +2
cars — the 1963–1973 Elan and 1967–1974 Elan +2 — hosted at
<https://elanregistry.org>. It began in January 2003 after a thread on
LotusElan.net asked whether a register existed.

Its product is **accuracy over time**. Anyone can photograph a car; the
registry's value is that a chassis number can be traced across decades of
owners, restorations, colour changes and sales, and that the record is still
right years later. Almost every design decision follows from that: audit
trails on car records, ownership transfer as a reviewed workflow rather than a
self-service edit, and a periodic prompt asking owners to confirm their data
still holds.

It is a single-registrar community project, not a commercial platform. There is
one administrator, a small number of editors, roughly 1,500 active car records,
and about 60 new registrations a year.

## 2. Who uses it

| Role | Permission | Who they are |
| --- | --- | --- |
| **Visitor** | none | Anyone browsing. Can see the registry, statistics, and reference material without an account. |
| **Owner** | 1 (User) | A registered member. Owns zero or more car records and controls their own profile. |
| **Editor** | 3 | A trusted volunteer. Effectively a junior administrator — can curate car and owner data and approve transfers, but cannot touch system settings, backups, or destructive scripts. |
| **Administrator** | 2 | The registrar. Everything, including settings, backups, maintenance scripts, and account cleanup. |

Two things about this model routinely surprise people:

- **`isRegistryAdmin()` means admin *or editor*** — it is `hasPerm([2, 3])`
  (`usersc/includes/custom_functions.php`). Despite the name it is not an
  admin-only check. Anything gated by it, or by `requireAdminAjax()` which
  wraps it, is reachable by editors too.
- **Permission 3 (Editor) is not "below" 2 (Administrator)** in a numeric
  hierarchy. They are two separate grants; admin-only code calls UserSpice's
  `isAdmin()`, which matches level 2 exclusively.

**Terminology.** *Users* is the authentication concept (the `users` table,
sessions, UserSpice). *Owners* is the business concept (a person with cars in
the registry). The distinction is deliberate and is used consistently in code.

## 3. Capabilities

### 3.1. Public — no account needed

Public reach is deliberate: the registry exists to be found by someone
researching a chassis number.

- **Browse the registry** (`app/owner/cars/index.php`) — the full car list,
  filterable and searchable, served through DataTables with server-side
  processing so the ~1,500 records paginate without shipping the whole table.
- **View a car** (`app/owner/cars/details.php`) — the central page.
  Specifications, chassis, colour and engine, purchase and sale dates,
  comments, photo carousel, approximate location on a map, and factory
  cross-reference (labelled "Unverified") render identically for every
  visitor. The **complete field-level change history** is shown only to
  logged-in members (#2144); an anonymous visitor sees a prompt to log in
  instead of the table. Only the action buttons and the history card differ
  by viewer — "Log in to contact owner" for a guest, "Update Car" for the
  owner, an admin banner and edit link for staff, "Contact Owner" for
  another member. A car with no current owner (held by the `noowner` system
  account) has no Contact Owner action. Every viewer sees the status line
  "This car has no current owner." A member also sees a "Contact the
  Registry" button, which opens the feedback form. An admin also sees the
  admin banner and edit link, but no "Contact the Registry" button. A guest
  sees only the status line, with no "Log in to contact owner" link.
- **Factory records** (`app/owner/cars/factory.php`) — original build data
  matched to a chassis number where the registry holds it.
- **Statistics** (`app/owner/reports/statistics.php`) — production trends,
  geographic distribution, paint-colour popularity, and data-completeness
  charts across the whole registry.
- **Reference library** (`docs/reference/`) — chassis-number validation rules,
  a variant identification guide, factory paint codes, technical articles,
  workshop material, a bibliography, and a hardened PDF viewer for the Club Lotus documents.
- **Car stories** (`docs/car-stories.php`, `docs/stories/`) — long-form
  histories of individual cars.
- **Guides** (`docs/guides/`) — how-to material including the car-transfer FAQ.
- **Privacy policy** (`app/owner/privacy.php`).
- **Sitemap** (`app/api/shared/sitemap.php`) — XML for crawlers. A documented
  exception to the API conventions: no auth, no CSRF, no rate limit, because it
  must stay freely crawlable.
- **Join-failure beacon** (`app/api/shared/join-failure-report.php`) — records a
  join attempt that failed in the browser before it reached the server. Reasons:
  Turnstile failures (`turnstile_error`, `turnstile_expired`,
  `turnstile_not_loaded`), `js_exception`, `location_gps_failed`,
  `location_search_failed` (a location search failed; `status=` and the HTTP
  status, `api` for a refused search, or 0), and
  `client_validation` (form validation blocked the submit; field names only).
  `turnstile_error` holds Cloudflare's error code. A `js_exception` from an
  unhandled rejection holds the reason's type (`type=`), its value (`value=`)
  or key names (`keys=`), and a source hint: `turnstile=` (script state),
  `widget=` (widget state), and `t=` (seconds since page load). The browser
  sends at most 5 `js_exception` reports for each page load. The endpoint also
  carries no CSRF token, under ADR-019's exception for anonymous diagnostic log
  writes: a render-time token went stale and dropped the reports (#2227), and
  its own rate limit bounds abuse instead.

Note that these pages still call `securePage()`. In UserSpice that registers the
page for permission lookup; it does not by itself require a login. Public versus
private is decided by `PagePermissionClassifier`, which treats `app/admin/*`,
anything containing `admin` or `edit`, `app/owner/contact/*`, `app/api/*` and
`usersc/*` as private, and most other paths — including the car list, car
detail, factory and statistics pages — as public.

### 3.2. Owner — logged in

- **Register and manage an account** — UserSpice handles registration, login,
  password reset, remember-me, TOTP two-factor and passkeys. The registry adds
  Cloudflare Turnstile on public forms for spam resistance.
- **Add and edit cars** (`app/owner/cars/edit.php`) — specifications, dates,
  notes, links, and photographs. Every change is written to `cars_hist` by
  database trigger, so the record's history survives the edit. A GET link
  `edit.php?car_id=N` (the verification email Update button) opens that car
  for its owner, an admin or an editor. A denied GET redirects to the cars
  list. A denied POST logs the user out.
- **Upload photographs** — stored as a JSON array of filenames in `cars.image`,
  with files under `userimages/{carid}/` and resized variants generated at 100,
  300, 768, 1024 and 2048 px. Images are re-encoded through GD during resizing,
  which discards EXIF metadata including GPS coordinates from the generated
  variants.
- **Mark a car sold** — the record stays in the registry; the sale becomes part
  of its history rather than removing it.
- **See and fix paused registry email** (`usersc/account.php`) — a
  dismissable notice names an address whose registry email is paused (opted
  out, bounced or blocked), gives the reason, and links to Account Settings
  to fix it.
- **Resume registry email** (`usersc/user_settings.php`) — an owner can clear
  their own opt-out, without an admin. The opt-out covers all registry email
  except account mail. A bounce or a block clears when the owner confirms a
  new address, or when an admin clears it.
- **Request an ownership transfer** (`app/api/cars/transfer-request.php`) — when
  you buy a car already in the registry, you request it rather than creating a
  duplicate. There is no "claim this car" button on the detail page: the entry
  point is the Add Car form — typing an already-registered chassis triggers the
  transfer flow. The server blocks self-transfer and duplicate pending
  requests. See [§4](#4-how-the-capabilities-connect) for what happens next.
- **Contact another owner** (`app/owner/contact/owner.php`) — the first message
  is relayed through the site so neither address is exposed. The endpoint
  (`app/api/contact/send-owner-email.php`) verifies the recipient actually
  owns the referenced car before sending. It sends nothing to an owner who
  has no profile, who opted out, or whose address bounced or is blocked, and
  it gives the sender the same response as for a sent message (`SendPolicy`,
  see EMAIL_SYSTEM.md). The endpoint refuses a `noowner` recipient with a 409
  response and a readable message. It writes no log row and no `EmailError`
  row for that refusal. The endpoint also refuses an owner whose address is
  malformed, with a 409 response and a readable message. It writes an
  `EmailError` row under the sender's user id. The row's note names the
  recipient's user id (`to_user_id=N`), so an admin can correct the
  address. The form page redirects a `noowner` car to the car details page
  with an information message.
- **Send feedback to the registrar** (`app/owner/contact/index.php`).

### 3.3. Editor and administrator

The admin surface is split across two separately-gated parent pages, and the
split *is* the permission boundary:

**`app/admin/index.php` — administrators and editors**

- **Car management** — the ownership-transfer queue, plus reassigning, merging
  and permanently deleting car records.
- **Manage cars** — data-quality triage; find incomplete or suspect records and
  contact the owner about them.
- **Car Photos** — administrators and editors. The tab lists cars with detached
  photos or a reversed photo order. Cars with an earlier order come first. Tick
  **Reattach** for each detached photo, and **Restore order** for the car. Click
  **Apply** in a row to change that car, or **Apply selected** to change all
  ticked cars. Click **Ignore** to hide a car that needs no change. **Show
  ignored cars** lists the hidden cars, and **Undo ignore** shows a car again.
  The tab writes only `cars.image` and `logs`; the `cars_update` trigger
  writes `cars_hist`. It deletes no file. Ignore decisions live in `logs`, so
  clearing the logs shows ignored cars again. See
  [CLASSES.md § CarPhotoRecovery](CLASSES.md#carphotorecovery).
- **Owner management** — search owners, edit profiles, re-sync a profile's
  location to the cars it owns.
- **Account cleanup** — the page is reachable by editors, but the delete and
  restore actions are administrator-only.
- **Verification System** — feature switch that stops the automatic
  verification send batch. The Brevo webhook and the Brevo cron jobs still
  record delivery events while it is off. Visible to both roles (read-only for editor); defaults off,
  gated on live Brevo/cron readiness checks. Admin can toggle it; enabling
  while a prerequisite has failed is refused, disabling always succeeds. See
  [EMAIL_SYSTEM.md § Verification System Feature Switch](EMAIL_SYSTEM.md#verification-system-feature-switch).
- **Email Delivery** — administrators only. The page hides the tab from
  editors. It lists each mail sent through Brevo with its stored webhook
  outcome. It is read-only and makes no Brevo call. See
  [EMAIL_SYSTEM.md § Admin Email Delivery Tab](EMAIL_SYSTEM.md#admin-email-delivery-tab-2102) (#2102).
- **User verification & email status** — the admin user-detail page surfaces
  per-car verification state (freshness badge), bounce status, and Brevo
  suppression reasons via the user form hook, letting admins diagnose email
  delivery problems directly from the user profile.

**`app/admin/maintenance.php` — administrators only**

Single page, no tabs (#1225): database backups, the fix/maintenance script
runner, and one-time migration scripts are all immediately visible. Live
health signals (backup attention, pending migrations) surface as header
chips and a conditional alert, replacing the former read-only Health
dashboard. The former Configuration/Settings tab (image/email/expiry
settings) was removed in #1067 — those values are now `config.php`
constants / `.env` vars, not a web-editable DB-backed settings tab.

**Administrator-only regardless of which page hosts them:** backup operations,
execution of any fix or maintenance script, settings updates, and account
deletion/restoration. The fix-script runner enforces this itself rather than
relying on the page it is embedded in — so an editor cannot reach a destructive
script even if a page were mis-registered.

**Car verification** — the annual "is this still correct?" prompt to
owners. The original implementation was removed in #1613 (was broken end to
end and unreachable from any navigation). The rebuild's send pipeline
shipped in v2.30.3 — a real, working, unattended cron send exists — but the
job ships paused (`er_cron_job_runs.enabled = 0`) and the site-wide feature
switch defaults off; an admin must explicitly turn both on before any real
verification email goes out. See [§6](#6-what-is-deliberately-not-built).
Which owner actions count toward a car's freshness is listed in
[CLASSES.md § CarRepository, "What resets `owner_last_updated`"](CLASSES.md#carrepository).

### 3.4. System — runs without a person

- **Audit trail** — three database triggers write every car insert, update and
  delete into `cars_hist`. This is the mechanism the registry's accuracy claim
  rests on. It has no actor column, so *what* changed is guaranteed while *who
  changed it* depends on discretionary `logger()` calls.
- **Application logging** — `logger()` with `LogCategories` constants
  throughout; roughly 90+ categories, consistently adopted.
- **Transactional email** — Brevo, via a plugin that overrides UserSpice's
  global `email()` function and sends over the HTTP API because the host blocks
  SMTP. Templates live in `app/views/email/`.
- **Backups** — `BackupManager` dumps a named set of critical tables into
  `backups/`. It exports, verifies and cleans up. **It has no restore method**;
  restoring a dump is a manual operation outside the application.
- **GDPR deletion** — when a user is deleted, a UserSpice post-delete hook
  (`usersc/scripts/after_user_deletion.php`) transactionally reassigns their
  cars to a system account named `noowner`, hard-deletes their profile row,
  deletes their email delivery events (`er_email_events`) and their Brevo
  plugin message rows (`plg_sendinblue_messages`), and expires any pending
  transfers. The car records — the registry's actual value —
  survive; the personal data does not. See ADR-010.
- **Schema migrations** — Phinx, applied automatically on deploy by the
  server-side post-receive hook. See ADR-009.
- **Edge caching** — Cloudflare. Rocket Loader and Email Obfuscation must stay
  disabled; both inject inline scripts that break the CSP nonce policy.

## 4. How the capabilities connect

Four relationships explain most of the system's behaviour.

**Ownership transfer is reviewed, not peer-approved.** An authenticated user
requests a car; the request lands in the admin queue; an **administrator or
editor** approves or denies it (`process-transfer-approve.php` line 28 is
`requireAdminAjax('transfer approval')`). Approval is transactional: it claims
the pending row, moves `cars.user_id`, writes a `cars_hist` row with
`operation='NEWOWNER'`, commits, then sends a best-effort email.

This matters because it is easy to assume otherwise. ADR-008 explicitly
considered letting the current owner approve directly — "Alternative D, Peer
Approval" — and **rejected** it for removing admin oversight. The registry has
no current-owner consent step. A `security_token` column is written when a
request is created and **never read anywhere in production code**; there is no
email-link possession-proof flow. Requests carry a 30-day window, and nothing
enforces expiry automatically — admin queries filter on the timestamp.

**Verification is what keeps the data true — and it is built but not turned
on.** The intended cycle is: periodically email an owner, they confirm / mark
sold / update, and the record's freshness clock resets. That cycle was
broken for years (see §6) and its send pipeline shipped in v2.30.3 — the
cron job, the email composition, the public confirm/sold/opt-out landing
page, and the eligibility rules (staleness, a 60-day re-send cooldown, a
2-sends-per-year cap, suppression, bounce, and malformed-address exclusion) all exist and are
exercised by an integration test suite. What is missing is an admin turning
it on: the job ships paused (`er_cron_job_runs.enabled = 0`) and the
site-wide feature switch defaults off (`er_verification_settings.enabled = 0`),
so until both are explicitly enabled, every other feature still reads from
records that nothing re-checks — the same practical state as before v2.30.3,
by deliberate choice rather than by gap. Since v2.30.0 (#1872) the
scheduled-job transport — UserSpice's `cron.php`, triggered every 10 minutes
on every environment — exists independently of this feature (see
[DEPLOYMENT.md — Cron Transport](DEPLOYMENT.md#cron-transport-userspice-cron-manager)).

**Deletion preserves the car, not the person.** Because the registry's value is
continuity of the car record, GDPR erasure reassigns cars to `noowner` rather
than cascading a delete. A car whose owner left the registry keeps its history.

**The denormalised `cars` table caches owner data.** Owner name, email and
location are copied onto each car row for query performance, and kept in sync by
triggers and an explicit admin re-sync tool. Never write the denormalised
columns directly — update the profile and let the sync run (ADR-002).

## 5. Privacy and data protection

The registry holds real people's names, locations and cars, and the privacy
posture is more deliberate than most hobby projects.

- **Location is coarse by construction, and this is the main protection.**
  There is no address field anywhere. Owners pick a city/region from an
  autocomplete or use a one-shot GPS reverse-geocode, so the stored coordinate
  is a place centroid. `LocationService` rounds it to four decimals before
  storage. Location also belongs to the **owner's profile, not the car** —
  every car a person owns shares one coordinate, so a car's position is really
  "roughly where its owner is."
- **The statistics map adds a further offset; the car page does not.** The
  aggregate map applies a deterministic per-car jitter of up to ~0.01°
  (~1.1 km) — `sin($car->id) * 0.01` — stable across page loads. The
  single-car detail page renders the stored coordinate directly, with an
  "approximate location" caption that is a label, not a transformation. The
  privacy policy's "we deliberately fuzz the location data" is therefore true
  of the map view specifically; on a car page the imprecision comes entirely
  from the coordinate being a city centroid to begin with.
- **Photo metadata is discarded.** Uploads are re-encoded through GD during
  resizing, which drops EXIF including GPS tags. Uploaded filenames are also
  discarded and regenerated server-side (`img_<32 hex>`), and MIME type is
  sniffed with `finfo` rather than trusted from the client. *(Unverified:
  whether the original, as distinct from the resized variants, is re-encoded.)*
- **Email addresses are never exposed.** Owner-to-owner contact is relayed
  through the site; correspondents can move off-site afterwards by choice.
- **Right to erasure is supported** but not self-service — the privacy policy
  directs users to email the registrar, and deletion is performed by an
  administrator. There is no export- or delete-my-data UI anywhere in the app.
- **Profile updates cannot escalate privilege.** `Owner::update()` filters
  input through hard-coded allowlists — `fname, lname, email, password` for the
  user row and `city, state, country, lat, lon, website` for the profile.
  `permissions` and `active` are not writable through this path.
- **A car's public page shows more than most people expect.** Car list, car
  detail, factory records, statistics and the privacy policy are all **public**
  — no login. A car page renders the full specification, photo carousel, map,
  and owner's first name and city to anonymous visitors. The complete
  field-level change history is members-only (#2144). Only the action buttons
  and the history card vary by viewer. Privacy comes from what is never
  stored or shown — last name and email address are not on the page for
  anyone — rather than from per-viewer redaction.
- **Public read endpoints carry no CSRF gate, and (as of #2018) no rate limit
  either.** The car list, factory records, and statistics endpoints are all
  public and read-only: they change no state, require no login, and return no
  data beyond what the corresponding public page already renders. Per
  [ADR-019](adr/ADR-019-no-csrf-on-public-read-only-endpoints.md), these
  endpoints carry no CSRF token check — that eliminates the stale-token
  failure when a session ends. Rate limiting was ADR-019's substitute control,
  but was itself removed from these endpoints by #2018 (production
  log/performance complaint about `us_rate_limits` row growth), leaving them
  with no app-layer abuse control at all. See ADR-019's 2026-09-08 update for
  the full rationale and the alternative (#2015) that was not chosen. The car
  history endpoint requires login (#2144) and still carries no CSRF token, for
  the reasons ADR-019's Notes record.

## 6. What is deliberately not built

Recording these prevents the most expensive documentation failure: a future
reader assuming an absent feature was an oversight and "restoring" it.

- **No peer-approved transfers.** Rejected in ADR-008 as removing admin
  oversight. The unused `security_token` column is a remnant of that design and
  is reserved for it, not evidence it exists.
- **No self-service account deletion.** Erasure is deliberately a
  human-reviewed action, because it reassigns car records.
- **No automatic transfer expiry.** The 30-day window is enforced by query, not
  by a sweep job — an accepted simplification.
- **No public write API.** All AJAX endpoints are first-party, CSRF-protected
  and session-bound. Two endpoints have no user session: `sitemap.php`
  (read-only) and the Brevo webhook (`app/api/webhooks/brevo.php`, which
  requires a bearer token).
- **No general-purpose email campaign tooling.** Transactional mail only.
- **No ORM.** Queries are hand-written against UserSpice's `DB` wrapper
  (ADR-001).
- **jQuery cannot be removed.** It is a UserSpice 6 dependency, not a project
  choice (ADR-015, ADR-016).
- **The rebuilt verification flow exists but is switched off.** The original
  implementation was removed entirely in #1613 (`app/admin/verify/` — a
  broken emailed link, a session-bound CSRF token that could never match a
  recipient's session, an admin-only auth gate on what was meant to be an
  owner-facing page, no navigation linked to it). The rebuild shipped the
  data model in v2.30.0 (#1155), the send pipeline in v2.30.3, and the admin
  dashboard (#1156, extended by #1896 with the queue, activity feed, status
  chips and owner-level Mark Bounced / Clear Bounced actions, and since #2357
  Clear Block / Clear Opt-out). See [§3.3 "Car verification"](#33-editor-and-administrator) and
  [§4 "Verification is what keeps the data true"](#4-how-the-capabilities-connect)
  for why the feature switch still defaults off.

## 7. What is built but broken or incomplete

Verified against code. Each of these is a real gap, not a documentation error.

- **`TransferStatus::Approved` and `::Expired` are never written.** Production
  transitions go straight from `Pending` to `Completed` or `Denied`.
- **`car_transfer_requests.security_token` is write-only** (see §4).
- **`BackupManager` cannot restore.** Export, verify and cleanup only, despite a
  `backups/rollback/` directory existing.
- **Audit coverage is cars-only.** There is no `users_hist` or `profiles_hist`;
  owner and profile changes rely on discretionary logging with no database-level
  guarantee.
- **No email queue or retry.** Send failures are logged and dropped. Brevo
  delivery events are recorded per owner in `er_email_events` (see
  EMAIL_SYSTEM.md).
- **Chassis validation rules are duplicated in three places** — the
  `ChassisValidator` class, the prose on `docs/reference/chassis-validation.php`,
  and the help modal in `edit.php`. They currently agree, but the prose is
  hand-maintained rather than generated from the class, so they will drift.
- **`docs/reference/identification-guide.php` is orphaned from its own index** —
  live, navigation-linked and in the sitemap, but absent from the card grid on
  `docs/reference/index.php`.
- **`docs/reference/paint-colors.php` is hardcoded**, carrying an explicit
  `TODO: Move to database table`.
- **`CLAUDE.md`'s `userimages/orphan/` claim looks stale** — no live code path
  writing there was found; the only reference is in an archived README.
- **The Data Quality dashboard computes `has_sold_date` and throws it
  away.** `StatisticsDataService::getDataCompleteness()` selects
  `COUNT(solddate) AS has_sold_date` on every request and ships it to the
  browser, but nothing in `app/assets/js/statistics.js` reads it. Its
  `verified_cars` field is shown as "Fresh (12 mo)", the seventh vector on
  the radar chart. It counts sold cars, so it does not match the Verified
  badge. See [CLASSES.md § CarRepository](CLASSES.md#carrepository).

## 8. Where to read more

| Topic | Document |
| --- | --- |
| Database schema and relationships | [DATABASE.md](DATABASE.md) |
| Application classes | [CLASSES.md](CLASSES.md) |
| Request lifecycle and initialization | [PAGE_LOADING_FLOW.md](PAGE_LOADING_FLOW.md) |
| Error handling and API conventions | [ERROR_HANDLING.md](ERROR_HANDLING.md) |
| Audit logging categories | [LOG_CATEGORIES.md](LOG_CATEGORIES.md) |
| Email configuration | [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md) |
| Backups | [BACKUP_SYSTEM.md](BACKUP_SYSTEM.md) |
| Why decisions were made | [adr/](adr/) |
| Local setup and first change | [CONTRIBUTING.md](../../CONTRIBUTING.md) |
| Installation on a server | [Production installation guide](https://github.com/elan-registry/registry/wiki/Registry-Installation-Production) (wiki) |
| Concepts and onboarding | [GitHub Wiki](https://github.com/elan-registry/registry/wiki) |

---

**Maintenance note.** This document describes *what the system does*. When a
capability is added, removed, or changes who can perform it, update this file in
the same pull request. Sections 6 and 7 are the ones that rot invisibly — a
deliberate omission that gets built, or a broken feature that gets fixed, leaves
this document quietly wrong with no other signal.
