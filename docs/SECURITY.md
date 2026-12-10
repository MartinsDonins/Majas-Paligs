# Security — Mājas Palīgs

Baseline: OWASP Top 10 (2025) + GDPR. Architecture context: `BRAIN/PLANNING.md` §4–5.

## Keys (SEC-005)

| Key | Purpose | Never |
|---|---|---|
| `APP_KEY` (+ `APP_PREVIOUS_KEYS`) | Laravel encryption (cookies, encrypted casts, TOTP secrets) | used for invites, plates, HMACs |
| `INVITE_KEY` | HMAC of invite codes; HKDF-derived key for e-mail/IP/token HMACs | rotated without re-printing letters |
| `PLATE_ENC_KEY` | XChaCha20-Poly1305 plate ciphertext (Package C) | shared with any other purpose |
| `PLATE_INDEX_KEY` | per-building HKDF → HMAC blind index (Package C) | shared with any other purpose |
| `CONTACT_ENC_KEY` (+ `CONTACT_ENC_KEY_PREVIOUS`) | XChaCha20-Poly1305 roster ciphertext (name, phones, e-mail, comment; AD binds building + table + row + field) and the sealed roster import files (round 2, SEC-011) | shared with the plate keys or any other purpose (ProductionGuard refuses reuse) |
| `CONTACT_INDEX_KEY` | per-building, per-field HKDF → HMAC blind index of roster phones / e-mails | shared with any other purpose |
| `WEBPUSH_VAPID_PRIVATE_KEY` (+ `_PUBLIC_KEY`, `_SUBJECT`) | signs Web Push requests to the browsers' push services (round 5, UI-006); optional — empty = push off | shared with any other purpose; rotated casually (every subscription dies) |

- Generate: `php artisan majas:keys` (prints) or `--write` (fills empty values in a local `.env` only).
- Production values live only in Coolify environment variables, never in git.
- **Offline escrow:** after generating production keys, the platform admin stores all of them (APP_KEY, INVITE_KEY,
  the two plate keys and the two roster keys) in two
  places offline (sealed envelope at the CoreDigify office safe + an encrypted password-manager vault entry
  with a separate master). Record the date and key version in `BRAIN/MANUAL-TODO.md` (no key material).
- **Restore drill (every 6 months):** restore the latest encrypted DB backup into a scratch Coolify project,
  inject the escrowed keys, run `php artisan tinker --execute="app(App\Audit\AuditChainVerifier::class)->verify(0)"`
  and log in with a test account. Rotating `INVITE_KEY` invalidates all printed codes — only before a new print.
- **Plate keys (Package C):** rotate `PLATE_INDEX_KEY` by replacing it and running `php artisan plates:rekey`
  (all buildings, one transaction each). Rotate `PLATE_ENC_KEY` by setting the new value, putting the old one in
  `PLATE_ENC_KEY_PREVIOUS`, running `php artisan plates:rekey`, verifying a lookup, then removing
  `PLATE_ENC_KEY_PREVIOUS` and escrowing the new key. A failed building aborts alone and alerts the platform admin.
- **Roster keys (round 2, SEC-011):** generate `CONTACT_ENC_KEY` + `CONTACT_INDEX_KEY` (`php artisan majas:keys`) and
  escrow them BEFORE the first roster import — without them nothing can be stored or read. Rotate with
  `php artisan contacts:rekey` (one transaction per building: every field re-sealed with the next key version, blind
  indexes recomputed); for a new encryption master put the old one in `CONTACT_ENC_KEY_PREVIOUS` during the run, then
  remove it and escrow the new key. Losing `CONTACT_ENC_KEY` loses the roster (the house can re-import its sheet).

## Parking data (Package C)
Two-level gate (L1 processing / L2 resident-facing) in policies, model guards and routes; plates only as
ciphertext + per-building blind index; residents get yes/no only; declarations always `pending` (no registration
oracle — `plate_lookups.result` is NULL for declarations, sightings and disputes, so the GDPR export cannot leak it
either); staff lists show NO plate data (vehicle alias from the ULID, sighting group ref from a hash of the blind
index — nothing is decrypted to render a list); reveals need a TOTP step-up + reason, are capped (10/day) and
visible to the data subjects; sighting photos are
re-encoded without EXIF and served by 5-minute signed URLs; police lists need four eyes and are never stored.
Retention: `prune:sightings` (photos 30 d, records 12 mo), `prune:plate-lookups` (6 mo, append-only guard),
`prune:vehicles` (30 d after permit / membership end or an unanswered re-confirmation, through
VehicleRemovalService), `prune:uploads` (Livewire temporary files, hourly).

## Resident roster and CSV imports (round 2, ADMIN-007 / DB-003)
Admin-only contact register of the house (decision D1): gate **L-R** (L-core + DPA scope `roster` + a notice covering
the roster) in the policy `before()`, the model guard (`GuardedByRosterGate`) and the UI. Names, phones, e-mails and
comments only as ContactVault ciphertext + per-building blind indexes; lists show masked values (`+371 2•••••45`,
`j•••@…`); "Rādīt kontaktus" / opening a contact need a fresh SECOND factor, are capped (100 per user per day) and
audited with the linked accounts as data subjects; the masked list itself is audited once per 10 minutes per filter
set; the CSV export needs building_admin + a strong step-up (passkey / TOTP of this session), 5 per building per day,
signed 10 minutes, never stored, formula-safe. Section elders see and edit only their own stairwells (404 for others);
officers, volunteers, residents, the manager and platform admins never reach it; it is excluded from the building
export, manager reports and every resident query. CSV imports (roster now, permits next): the upload itself is refused
below the kind's gate (the Livewire upload URL is not even issued); caps 2 MB / 2000 rows / 30 columns / 1000 chars per
cell, `.csv`/`.txt` + finfo; the file is sealed at once (ImportVault, AD = building + run + kind) and deleted at commit /
discard / 24 h (`prune:imports`); preview masks phones / e-mails; summaries and audit rows carry counts and codes only —
never cell values or file names; `paste` / `csv` / `payload` keys are redacted from logs and GlitchTip; the commit job
re-validates every row inside its savepoint under an advisory lock and reports failures by exception class only.
Retention: `prune:roster` ("Izvācies" + 30 d, contacts of archived apartments), `prune:imports` (24 h / 30 d).
GDPR: a contact is linked to an account only by a VERIFIED e-mail of an APPROVED member of the same apartment; the
self-service export contains the person's roster rows, account erasure deletes them (also below the gate) and tells the
admins a count only.
Permit register (round 2, PARK-011…013): guest permits stay NOT plate-bound — "seen with this guest permit" is a
separate `permit_plate_observations` row (PlateVault AD table `permit_plate_observations`, guest-only trigger, gate
L1 model guard, re-keyed by `plates:rekey`, `prune:permit-observations` after 6 months); register flags ("> 1
caurlaide", "viesu caurlaide vienmēr vienam auto") are SQL over blind indexes, never a decryption. The permit
issuer's CSV runs through the shared import pipeline: upload refused below L1 (D6, even the Livewire signed-upload request),
the file only as ImportVault ciphertext (XChaCha20-Poly1305 under PLATE_ENC_KEY for the kind `permits`, AD
`mp:import:v1|b:|r:|k:`), payload nulled at commit / discard / 24 h (`prune:imports`), preview masked (`AB••34`),
reports / audit / logs carry row numbers and codes only, commit needs a fresh dry-run, the issuer endorsement and an
MFA step-up. The manager list never contains plates; apartment numbers only with `include_apartments` after
`parking_rules_adopted_at` (DB CHECK manager-only + policy + service).

Round 4 parking (owner request 2026-12-09, PARK-014…PARK-017):
- **Lookup quota** (shared by "Atrodi caurlaidi", declarations, sightings and guest-permit reports): default
  **15 per user per hour, 60 per user per day, 400 per house per day** (was 5 / 20 / 200 — residents hit the hour
  limit while checking the few cars in their own yard). The answer is still one yes / no about the house's verified
  register, exact match only, every attempt is a `plate_lookups` row, the officer is alerted when one user checks the
  same plate 3 times a day, and the house alert at 50 % / 100 % stays. Enumeration stays impractical: a phone-sized
  burst of 15 per hour gives a yes / no for 15 guessed plates, never an apartment. The migration moves only houses that
  still carry the untouched old default; a house quota set on purpose is kept. "Ir caurlaide" means the plate is an
  ACTIVE (officer-verified) car bound to an ACTIVE, in-date MAIN permit — a returned / revoked / expired permit answers
  "Nav caurlaides" at once; it never says which apartment or which permit.
- **Guest-permit reports by residents** ("Viesa caurlaide" tab): approved member + L2 + module (PermitPolicy::
  reportGuest); every attempt consumes the shared quota (reason `guest_report`, result NULL) — also for an unknown
  permit number, so permit numbers cannot be guessed for free; the answer is "Paldies, atzīmēts" + only whether that
  guest permit NUMBER is active in the register (never anything that depends on the plate). The plate is sealed into a
  `permit_plate_observations` row (source `resident`, PlateVault AD, blind index, 6-month retention, re-keyed with
  the others), one row per permit + plate + day + reporter (partial UNIQUE), audited `permit.observe` (actor `self`)
  or `permit.guest_report` (not found). Reports are in the reporter's GDPR export. They feed the officer-only flags
  ("viesu caurlaide vienmēr vienam auto", "bieži ar viesa caurlaidi") — signals for a check, never a sanction.
- **Guest-permit analytics** (officer / admin, L1): counts over blind indexes only; cars as irreversible refs
  (`G-` + 6 hex of SHA-256 over building + bidx). "Rādīt numuru" = `RevealService::revealObservedPlate`: fresh
  step-up, reason (+ text for "other"), the SAME 10-per-day cap as every reveal (`observation.reveal` is in
  `RevealService::ACTIONS`), audited with the apartment members of a matching active car as data subjects + their
  e-mail notice. Threshold `PARKING_GUEST_FREQUENT_DAYS_30` (default 8 days in 30).
- **Quick permit entry** (officer / admin, L1): the same services as the issuer's list import (VehicleRegistry sealed
  plates, PermitService constraints) in one transaction per permit; live warnings carry codes only and cover permit
  numbers and plate FORMAT — never whether a plate is registered here or elsewhere (that would be a plate ↔ apartment
  check without reason, cap, audit or notice); a car active in another apartment is refused at save (`conflict`), as
  in every officer flow. Below L1 the page shows the explanation card only, and model guards refuse writes.

## MCP server (round 3, MCP-001, `docs/ADR/0008-mcp-server.md`, `docs/MCP.md`)
- `POST /mcp` (laravel/mcp, outside the `web` group: no session, cookie or CSRF). Only `Authorization: Bearer kmcp_…`
  personal access tokens of a **platform_admin** are accepted. A token is created on `/admin/platform/mcp` behind a
  **strong** step-up and shown once. Only SHA-256(secret) and a 4-character hint are stored. A token stops working when
  it is revoked, it expires, its owner loses platform_admin, or its owner's `auth_epoch` changes (any credential
  change). Every one of these cases gets the same 401.
- Scopes: `read`, or `read` + `write`. A write token expires within 30 days (DB CHECK). A write tool needs the `write`
  scope **and** `confirm: true`. Only then does `McpAccess::elevated()` let the token stand in for the session step-up,
  for its own user. The existing strong / mfa backstops (`BuildingRoleService::grant`, `TeamInvitationService`,
  `PlatformBuildingContext`) accept it there and nowhere else.
- Building access only through `PlatformBuildingContext` (new purposes `mcp_read` / `mcp_write`, unreachable from a
  session). No new context setter and no new scope lift.
- Privacy: results carry counts, statuses, ids, apartment and stairwell numbers and masked e-mail hints only.
  `McpPrivacy::assertClean()` withholds a result that has a personal-data key or an e-mail- or phone-shaped value.
  Audit `data` is shown only for code or number values. `reason_text` is never shown.
- Audit: `mcp.call` (tool, token, building, scope, outcome; never the arguments) on the platform chain, plus
  `platform.building_context` per building entered, plus the services' own building-chain rows.
- Throttles:
  - 10 failed authentications per 15 minutes per client bucket → 429;
  - 120 calls per minute per bucket;
  - 60 calls per minute per token;
  - 30 writes per hour per token.
- `app_status` reads the operator error log only through `ErrorLogReader` (see "Error log" below).

## House communication and Web Push (round 5, INFO-002/004/006/010, UI-006)
- **Modules** `announcements`, `calendar`, `polls`, `push` in `buildings.settings.modules`, all default OFF (Iestatījumi →
  Saziņa, building_admin). Resident pages answer 404 + "why closed" while off (`module:`). The data is house data under
  the core DPA scope; every write that involves a resident (read receipt, poll answer) needs gate **L-core** (model
  guards on `AnnouncementRead` / `PollVote` + `PollPolicy::vote`). **Open:** the building notice / DPA wording for these
  purposes is not in the document masters yet (legal review, MANUAL-TODO); `RetentionTable` lists the periods under the
  module tag `comms`, which a notice / DPA rendered for its modules does not include until then (only a draft of a house
  without any DPA scope lists every row).
- **Who writes:** building_admin for the whole house or any stairwell; section_elder only for their own stairwell
  (policies `createFor`, Filament scope options, service re-check). Residents write nothing but their apartment's poll
  answer. Every staff write is audited (`announcement.*`, `house_event.*`, `poll.*`) with ids, category and scope only —
  never the text.
- **Texts** are plain text (Blade-escaped, no HTML, no Markdown). `TextLinter` refuses (stricter than INFO-004's
  "warning", no override) door-code patterns ("kods 1234",
  "код домофона", "#1234") and `http://` links in LV and RU; calendar links must be `https://`.
- **Counts only:** read receipts (`announcement_reads`, one row per person) are rendered only as a number to staff;
  poll results are counts per option; no screen, export or Filament list names a reader or a voter. 90 days after an
  announcement expired its rows collapse into `announcements.reads_archived`; 30 days after a poll ended
  `poll_votes.voted_by_user_id` is set to NULL (the apartment's answer stays). Both by `comms:maintain` (every 5 min,
  majas_app). Erasure deletes the person's read rows and un-links their answers; the export lists both.
- **Web Push** (minishlink/web-push ^11, RFC 8291 aes128gcm + VAPID RFC 8292). Keys `WEBPUSH_VAPID_PUBLIC_KEY` /
  `WEBPUSH_VAPID_PRIVATE_KEY` / `WEBPUSH_VAPID_SUBJECT` (`php artisan majas:vapid-keys`), Coolify env only; escrow the
  private key with the other keys. Missing or malformed keys = push OFF everywhere (no crash, nothing queued). A new key
  pair invalidates every browser subscription (people switch notifications on again).
  - **Opt-in only:** the browser permission is asked only by the "Ieslēgt" button; every category is off until the
    person picks it (the first subscription pre-selects "Atslēgumi"); quiet hours delay the job to their end.
  - **Payload = no personal data:** house name + a fixed per-category sentence in the recipient's language + a
    same-origin path + a tag. Never the announcement title or body (staff text may contain anything). The service
    worker (`public/sw-push.js`) shows only those fields and opens only same-origin paths.
  - **Subscriptions** (`push_subscriptions`, platform account data like passkeys): endpoint, p256dh and auth only as
    APP_KEY ciphertext + a SHA-256 endpoint hash (one row per browser, max 5 per person). They arrive as a Livewire
    ACTION ARGUMENT (never a property / snapshot). Deleted on 404/410, after 10 failures in a row, on "Izslēgt", on
    "Noņemt" and on erasure; the export lists device label + dates only.
  - **SSRF guard:** the server POSTs to a URL the browser supplied, so `PushEndpointPolicy` accepts only `https://` on
    port 443 without credentials to the allow-listed push hosts (`config/webpush.php`: FCM, Mozilla autopush, Apple,
    WNS), checked at subscribe time and again before every send; Guzzle runs with redirects off and a 10 s timeout.
    Nothing about an endpoint, key or push-service response is logged; only the result enum leaves the sender.
- **E-mail digest** (`comms:digest`, daily): opt-in per person, only to a verified address, house texts only.

## Tenancy (A01)
Fail-closed row-level tenancy, composite FKs, allow-listed context setters and scope lifts — see
`docs/ADR/0003-row-level-tenancy.md`. Non-members get **404** on every `/b/{slug}` route.

## Database roles (A01/A09)
`database/sql/roles.sql` (superuser, once per cluster): `majas_owner` (schema owner; migrations only),
`majas_app` (DML; SELECT+INSERT on `audit_entries`; SELECT-only on chain heads/anchors; owns nothing),
`majas_retention` (prune commands only). Audit log: append-only, hash-chained per building + platform chain,
BEFORE INSERT trigger (SECURITY DEFINER, advisory lock), UPDATE always rejected, DELETE only by retention after
24 months via a SECURITY INVOKER guard with an anchor written first.

## Headers & CSP (A02, SEC-004)
- Resident app: strict nonce CSP (`script-src 'self' 'nonce-…'`), Livewire CSP-safe Alpine build, no
  `unsafe-eval`. HSTS, `frame-ancestors 'none'`, `X-Frame-Options: DENY`, Permissions-Policy,
  `Referrer-Policy: no-referrer`, `X-App-Version`.
- `style-src` additionally lists **one sha256**: the exact hash of Livewire's own `<style data-livewire-style>` block,
  taken from the served bytes of the same response (`SecurityHeaders::livewireStyleHashes`). wire:navigate parses the
  next page with DOMParser before it swaps nonces, so that block (with the next response's nonce) was reported as a
  `style-src-elem` violation on every navigation (Karen, round 1). No `'unsafe-inline'`, no other inline style is
  allowed; `wire:transition` (unhashable injected styles) is not used (CspLivewireStyleTest, Browser/CspNavigateSmokeTest
  with an enforced policy).
- **Tracked debt:** Filament panels (`/admin/b/…`, `/admin/platform/…`; the `/admin` chooser itself keeps the strict CSP) need `'unsafe-inline' 'unsafe-eval'` (Filament 5
  renders inline scripts without nonce and evaluates Alpine expressions). Panels are behind auth + step-up.
- `no-store` on `/join`, `/login/*`, `/step-up`, downloads, `/admin` and the panels.
- **nginx owns** `Strict-Transport-Security`, `X-Frame-Options`, `X-Content-Type-Options` and `Referrer-Policy`
  (`docker/nginx/security.conf`, every response including static files, `add_header_inherit merge`). It hides PHP's
  copies with `fastcgi_hide_header`, so each header is sent exactly once (production sent HSTS twice before 0.0.34).
  `SecurityHeaders` still sets the same values for runs without nginx; `SecurityHeadersOnceTest` keeps the two in sync
  and every `add_header` paired with its `fastcgi_hide_header`. CSP, Permissions-Policy, COOP and `X-App-Version`
  stay in PHP.

## Error log (A09, OPS-001)
- Table `app_error_events` (platform, no `building_id`): one row per fingerprint of a REPORTED exception — class,
  file:line of the first app frame, origin (`http` / `console` / `queue` / `mcp`), count, first / last seen, and a
  scrubbed message. Never stored: request data, URL, headers, user, building, IP, stack trace. 404s and validation
  errors are not reported, so they never appear.
- Scrubbing (`ErrorLogScrubber`, on write and again on read): SQL bindings and PostgreSQL `DETAIL` values, quoted
  values (identifiers kept), e-mails, IPs, phone numbers, licence plates, long tokens and query strings; then
  `RedactSecrets`; cut to 500 characters (DB CHECK).
- Writes are throttled (one per fingerprint per minute, 60 per minute in total) and never throw.
  `ERROR_LOG_ENABLED=false` switches the recorder off.
- Grants: `majas_app` INSERT + SELECT and UPDATE of `message, origin, count, last_seen` only (no DELETE);
  `majas_retention` SELECT + DELETE. **Retention: 30 days** after last seen (`prune:error-events`, daily 05:05).

## Secrets in URLs and logs (A.6a)
- Invite codes, login tokens and password-reset tokens travel only in URL **fragments** or POST bodies / Livewire
  action arguments; legacy `?c=` / `?t=` / `/login/confirm/{token}` / `/login/reset/{token}` are answered with 303 and
  discarded. Passwords travel only in POST bodies (native form on `/login`, Livewire action payloads elsewhere) and are
  never a rendered property; `password`, `password_confirmation`, `current_password`, `password_hash` are redacted log
  keys.
- The LV/RU toggle is a full reload. Only at the moment it is pressed, the invite code / link token / half-typed
  e-mail code of `[data-locale-keep]` fields goes to `sessionStorage` (this tab only), is read back once by the
  reloaded page of the same path within 60 s and deleted at once; it never enters a URL or the toggle's POST. The
  "code sent" step itself lives in the session (`App\Auth\PendingCodeStep`: address + time only, no code, lapses
  with the code's TTL).
- nginx `mp_noargs` log format: truncated IP (/24, /48), path without query string, redacted token paths,
  no referer; Docker json-file rotation (10 MB × 5) + Coolify 14-day retention.
- Laravel log tap `App\Logging\RedactSecrets`; Sentry/GlitchTip `App\Support\SentryScrubber`
  (`send_default_pii=false`).

## Authentication (A07)
See `docs/ADR/0005-auth-invite-email-pin.md`: hashed single-use tokens, POST-confirm magic links, rate limits,
identical responses, Argon2id PINs, weak-PIN deny list, MFA/step-up for elevated roles.
Review fixes 0.0.12:
- **MFA for roles:** building_admin, parking_officer and platform_admin step up with TOTP only
  (`StepUpService::requiresMfa`); section elders keep the e-mail code. An account with TOTP never accepts an e-mail
  step-up. TOTP cannot be replaced with the first factor: enrolment is refused while a secret exists, a first
  enrolment needs a fresh step-up, disabling needs a fresh TOTP step-up, enrolment never marks the session
  MFA-fresh; every change is audited (platform chain), mailed to the account and alerted for platform_admin.
- **Session epoch:** PIN set/reset, temp code, TOTP change, role revoke, "Aizmirst ierīces" and erasure bump
  `users.auth_epoch` and rotate the remember token; `EnsureSessionEpoch` (web group + both panels) ends every
  other live session at its next request.
- **E-mail codes:** 10 wrong codes per account per 24 h across tokens (login + step-up share the budget), then
  only the link works; count-only platform alert.
- **PIN DoS:** attempts on a locked handle or in a paused building no longer feed the building limiter; the daily
  lock is progressive (4 h → 24 h → 72 h, an elder reset clears it) with a count-only elder alert. The platform-wide
  `/join` monitor is alert-only and counts well-formed codes only; per-building 60/h (letter waves).

### Passkeys, trusted devices, sessions (0.0.23, `docs/ADR/0006-passkeys-trusted-devices.md`)
- **Second factor = passkey or TOTP** (replaces "TOTP only" above). A passkey login / tap (user verification
  required, exact `APP_URL` origin, counter enforced, single-use 5-min session challenge) is MFA — no TOTP prompt
  after it. E-mail and TOTP stay as fallbacks. Throttles: 120 option requests and 10 failed assertions per 15 min per
  device bucket (/24, /48).
- **Step-up levels:** `any` (e-mail code; elders) < `mfa` (passkey, TOTP or a trusted device; platform panel,
  building_admin, parking_officer) < `strong` (passkey or TOTP of THIS session). `strong` guards break-glass, granting
  a role to someone else (backstop in `BuildingRoleService::grant`), the platform role, adding / removing a factor.
  Sliding 2 h idle / 12 h max as before.
- **Adding a factor** (passkey or TOTP) needs a `strong` step-up when one exists, otherwise a fresh e-mail proof or a
  login < 15 min ago; it is audited and mailed. Removing a passkey / disabling TOTP needs `strong` and bumps the epoch.
- **Trusted device** (`__Host-mp_trusted`, 30 days, opt-in checkbox right after a passkey / TOTP): hash-only row bound
  to the user AND `users.auth_epoch`; never satisfies `strong`; created / used / revoked rows on the platform chain;
  mail on creation; revoke one / all in "Ieeja un drošība"; pruned by `prune:login-tokens`.
- **Sessions:** with the remember cookie the session lives 7 idle days (`SESSION_REMEMBERED_LIFETIME`), without it the
  cookie ends with the browser and the session after 120 idle minutes (`App\Http\Middleware\SessionLifetime`).
- **Lost every device:** `php artisan majas:reset-mfa <email>` (console only, after an out-of-band identity check)
  removes passkeys, TOTP and trusted devices, bumps the epoch, audits and mails; the person signs in by e-mail and
  enrols a new passkey. A platform admin can also run `majas:platform-admin <email>` to get a new TOTP secret.
- **CSP:** the passkey UI is two Alpine components in the Vite bundle (no inline script, no eval); the spatie package's
  routes / Blade / Livewire components are not registered (`dont-discover`).

### Passwords (round 4, AUTH-007, `docs/ADR/0009-password-primary-login.md`)
- **E-mail + password is the primary way in** on `/login` (native POST `/login/password`); e-mail code (`/login/email`),
  apartment code + PIN (`/login/pin`) and passkeys are the secondary ways in; `/join` is unchanged.
- **Storage:** `users.password_hash`, Argon2id via Laravel hashing (`MAJAS_ARGON_*` cost, rehash on login), hidden on
  the model, never exported (GDPR export says `has_password` / `password_set_at`), nulled on erasure.
- **Policy:** 10–128 characters; offline deny-list `resources/data/common-passwords.txt` (whole password and its core),
  keyboard / alphabet / digit runs (LV, RU), fewer than 5 different characters, the account's e-mail name and the
  product / house names. No HIBP or other online lookup.
- **Limiters:** per IP 20 wrong / h (cooldown message keyed to the device only), per account 5 wrong → 15 min and
  10 wrong / 24 h → password login of that account stops for the window (audit `password.locked`, count-only alert);
  `password-global` / `password-global-unknown` are alert-only; route throttle `login-password` 40 / 15 min per IP.
  Same answer and same Argon2id work (one verify against a cached dummy hash) for unknown e-mail, erased, no password, unverified e-mail, wrong
  password, cooldown. Only the password way in is limited: e-mail code, PIN and passkeys keep working.
- **Step-up:** a password login = the `any` level (like an e-mail login), never `mfa` / `strong`, never verifies the
  e-mail; for MFA roles it is not even that, and never the proof for enrolling a first passkey / authenticator. Administrators keep passkey / TOTP / trusted device; a password login on a trusted device asks for nothing
  else (no step-up, no passkey offer).
- **Set / change / remove** ("Ieeja un drošība"): needs an e-mail proven by a link / code and a fresh step-up
  (`strong` when the account has a second factor, otherwise `any`); bumps the epoch (other sessions, remember cookies,
  trusted devices end; this device keeps its session and gets a re-issued remember cookie); audited
  `account.password_set|changed|removed`, mailed.
- **Reset / first password:** `/login/reset#t=TOKEN`, HMAC-only `login_tokens` row (purpose `password_reset`), single
  use, 60 min, newest link only; same answer for unknown addresses; shares the e-mail login's mail budgets; validated
  before the link is used up; finishing it signs the person in (method `email_reset`, audited `account.password_reset`).
  `majas:platform-admin` e-mails a setup link while the account has no password; `majas:password-link <email>` sends
  one for support (audited `account.password_link_sent`). No password on the command line; no token printed or logged.
- **Remember-me:** `getAuthPassword()` stays `passwordless:{id}` for every account, so the remember cookie and
  Filament's `AuthenticateSession` never depend on the password hash; invalidation is the epoch bump + token rotation.

### Round 5 polish (UI-013, AUTH-008)
- **E-mail login for an address without an account** (owner report: "nothing came"): logging in never creates an
  account (only `/join` with an invite code, a team invitation or `majas:platform-admin` do). The screen stays the same
  for every address ("Nosūtījām vēstuli uz šo adresi…"), so whoever types an address still learns nothing; the MAILBOX
  of an unknown address now gets `NoAccountNotice` ("ar šo e-pastu vēl nevar ieiet — pievienojieties ar kodu no
  pastkastītes vēstules", a link to `/join`, no token, no code, no house). It goes out through the same synchronous path
  and the same budgets as a login mail (3 per address / 15 min, 10 per IP / h), which also removes the old timing tell
  (known address = SMTP round trip, unknown = instant). Spam exposure per address is the same as for an existing
  account. `MagicLinkTest`.
- **"Atcerēties šo telefonu" default** (`App\Auth\RememberDefault`, every way in: password, e-mail code / link, PIN,
  password reset, `/join`, team invitation): ticked on a phone / tablet (`Sec-CH-UA-Mobile: ?1` or a phone / tablet
  User-Agent), NOT ticked on a computer or an unknown device ("Atcerēties šo datoru"), which is more often shared. The
  person can change it; a pending e-mail code keeps the choice made before. `RememberDefaultTest`.
- **PIN timing:** `PinHasher::dummyVerify` now keeps one cached dummy Argon2id hash per cost setting (like
  `PasswordHasher`); before, an unknown / locked handle paid a fresh hash + a verify against a wrong PIN's single
  verify.
- **Password nudge (AUTH-008):** after a login without a password, an account with a verified e-mail and no password
  sees one banner "Iestatiet paroli, lai turpmāk ieietu ātrāk" → "Ieeja un drošība" (session flag per login; "Nerādīt
  vairs" = `users.password_nudge_dismissed_at`, a UI preference: in the GDPR export, nulled on erasure). Dismissal is a
  CSRF-protected POST; it changes nothing about how the account signs in. PIN-only accounts never see it.

### Team invitations (0.0.26, ADMIN-006, ROUND2-SPEC §2)
- `role_invitations` (tenant): the invitee's e-mail only as APP_KEY ciphertext (shown to building_admin), an HMAC
  (`Keys::identifier`, label `role-invite:`) for matching and a masked hint; the 32-byte token only as SHA-256. The
  token travels in the URL fragment (`/team-invite/{slug}#t=…`), is passed to Livewire as an action argument (never a
  property), 7 days, single use, max 3 resends (each a new token; the old link and its codes die at once).
- Issue / resend = granting a role to someone else: building_admin + **strong** step-up; revoke: mfa. 20 per building
  per day; never `manager_viewer`; self-invites refused. App role has no DELETE; `prune:role-invitations` deletes rows
  30 days after accepted / revoked / expired.
- Accepting: lookup only inside the bound building (another slug finds nothing), the same neutral text for every
  invalid case, 10 tries / 15 min per device. A 6-digit code (`login_tokens.purpose = team_invite`, bound to the
  invitation, shared 10/24 h wrong-code budget) proves the address; only then is an account created (18+, account
  notice) or the existing one signed in. Never across e-mails (HMAC compare). `BuildingRoleService::grant` skips the
  inviter's strong check only for that open, unexpired invitation (same building, inviter, role, stairwell, token).
- Last-admin guard: the last building_admin cannot be removed from the house panel (policy + service); hand over by
  inviting a new admin first. Audit rows carry ids, role and stairwells — never the e-mail.

### House opening and documents (ROUND2-SPEC §3, GOV-010 / GOV-011 / GOV-012)
- Gate inputs have ONE writer each: controller, mandate, DPIA date and the parking switch only in the opening wizard
  (building_admin + fresh second factor, audited `opening.*`); the DPA date / ref / scope only on the platform
  (`PlatformBuildingContext`, purposes `dpa_record` / `opening_review`). Every change runs CoreGateMonitor,
  ParkingGateMonitor and RosterGateMonitor; the settings page shows the gate inputs read-only.
- Gate L-R (`RosterGate`) = L-core + DPA scope `roster` + a current notice covering `roster`; `GuardedByRosterGate`
  is the model guard for the roster tables (ADMIN-007); a regression is audited `gate.roster.closed` and alerted.
- Document masters (`document_templates`) are platform-only and immutable once published (DB trigger, no delete);
  a house document (`building_documents`) is frozen in the database once it left `draft`. Only editable blocks can
  be written (`DocumentService::saveBlocks` refuses locked keys, also from a forged Livewire call).
- `TemplateLinter` before finalise / publish: locked blocks and text outside markers unchanged, required markers
  present, known placeholders only, no raw HTML, https links only, no phone- or plate-shaped strings, LV + RU filled.
- Rendering (A02/A03): placeholder values are Markdown-escaped, Markdown → HTML with league/commonmark
  `html_input: strip` + `allow_unsafe_links: false`; DPIA answers are HTML-escaped; PDFs via dompdf (DejaVu Sans).
  The public notice page prints only this sanitised HTML. Bodies carry no personal data besides the controller
  name / contact the house typed.
- `RetentionTable` is the single source of the periods shown in the notice and DPA annex B; a test checks every row
  against its prune command.

### First run: platform house page, self-link, view switch (FIRSTRUN-001)
- **Platform house page** `/admin/houses/{slug}` (resident shell, strict CSP, `no-store`): platform_admin only (404 for
  everyone else), fresh second factor. It reads ONE house inside `PlatformBuildingContext` (purpose `house_overview`,
  platform-chain entry per page open): gate status, structure counts, open DPA requests and the platform admin's OWN
  role / membership — no resident data. The `/admin` chooser, `/start` and the platform dashboard ("Sākt šeit") list
  every house through `BuildingIterator` with the same non-personal summary (`App\Platform\PlatformHouses`). A
  platform_admin who opens `/admin/b/{slug}` or `/b/{slug}` of a house where he holds no role is redirected to that page
  instead of a 403 / 404 — he may know every house, so there is no enumeration risk; everybody else keeps the 404.
  The Filament switcher still lists only houses where the person holds a role (ROUND2-SPEC §1.3).
- **"Kļūt par šīs mājas administratoru"**: the platform admin grants building_admin to HIMSELF only, after a strong
  step-up (passkey / TOTP of this session), inside `PlatformBuildingContext` (purpose `role_bootstrap`); audited
  `role.grant` (house chain) + `platform.self_admin` (platform chain); the house's other administrators are told; the
  Komanda page marks the role "Piešķīra sev (platforma)".
- **"Piesaistīt mani dzīvoklim" — documented exception to "never self-approve":** a platform_admin may link HIMSELF to
  one apartment of a house and the membership is APPROVED at once (`approved_by` = the member). Reason: a house's first
  administrator is usually also its only one, and nobody else could approve him (owner's production run, 2026-10-22).
  Limits: platform_admin only, strong step-up, own account only, one active membership per house, gate L-core must be
  open (the ApartmentMembership model guard still applies), purpose `self_link` on the platform chain +
  `membership.self_link` (reason `self_approved`) on the house chain, other approved members of the apartment are
  notified, and Dalības shows "Pašapstiprināts". A building_admin who is NOT platform_admin can request his own
  apartment without a letter (fresh second factor), but it stays **pending** — another administrator or the stairwell
  elder approves it; the approval policy (`ApartmentMembershipPolicy::canDecide`) is unchanged.
- **View switch** "Iedzīvotāja skats ⇄ Admin skats": shown only to someone with a manage role or platform_admin.
  `GET /view/{admin|resident}?b={slug}` remembers the choice in the encrypted, HttpOnly `mp_view` cookie (1 year) and
  redirects only to targets the person may open anyway (`canAccessTenant`, platform house page, `/admin`, `/home`); a
  malformed or unknown slug falls back to the generic entry. The cookie grants nothing.
- **Closed modules** answer 404 as before (`module:` middleware), but a member sees why and who opens it; only the
  house's building_admin gets the link to the fix. At the FIRST L-core opening, heating + outages are switched on
  (both inside the DPA scope and notice already) unless the admin chose one before; audited `opening.first_open`.

## Client IP (A04/A07)
- nginx's realip module is the ONLY place the client IP is resolved; Laravel trusts proxies for
  `X-Forwarded-Proto/Port` only — never for the IP.
- **Production today = Traefik only (no Cloudflare)** → `TRUSTED_PROXY=local` (docker/compose.prod.yaml):
  `X-Forwarded-For` is accepted from the Docker / private ranges and walked right-to-left (`real_ip_recursive on`),
  so `REMOTE_ADDR` = the first untrusted hop = the address Traefik saw. A spoofed `X-Forwarded-For` from a visitor
  only adds entries to the LEFT of the one Traefik appends, so it cannot change the result. Until 0.0.20 the stack ran
  with `TRUSTED_PROXY=cloudflare` without Cloudflare: every visitor was the Traefik container (172.28.0.x) and all
  IP limiters (PIN, e-mail link, code, `/join`, locale) were one shared bucket — a few typos locked everyone out.
- **If Cloudflare is ever put in front (orange cloud):** switch to `TRUSTED_PROXY=cloudflare` (`CF-Connecting-IP`
  from Cloudflare ranges) and allow 80/443 on the server only from Cloudflare ranges (or Authenticated Origin
  Pulls), otherwise a client reaching Traefik directly could send its own `CF-Connecting-IP`.
- Smoke test after every infrastructure change: `curl https://<host>/up/ip` from a known client must print that
  client's own /24 (or /48), never a Cloudflare or 172.x prefix.

## Redis and database transport
Redis holds sessions (auth id, step-up freshness, pending TOTP secret, pending WebAuthn challenges), limiters, the PIN pause and TOTP replay
markers: `REDIS_PASSWORD` is mandatory in `docker/compose.prod.yaml`, the app refuses to boot in production
without it or with `DB_SSLMODE` disable/allow/prefer (`App\Support\ProductionGuard`), sessions are encrypted
(`SESSION_ENCRYPT=true`). Keep Redis on the private Coolify network only.

## Parking — round 5 neighbour tools (PARK-020…023)
Three house toggles (`settings.parking_features`: `owner_notice`, `problem_reports`, `guest_passes`), all **OFF** by
default; resident pages exist only with parking L2 + module + the toggle (404 otherwise; policies re-check approved
membership). Changing a toggle or a limit (`settings.parking_limits`) needs building_admin + a fresh step-up
(`updateParkingGate`) and is audited as `settings.update`.
- **"Paziņot auto īpašniekam"** (owner notice): the answer is exactly the "Atrodi caurlaidi" yes / no (same
  `isRegistered` predicate, or an active digital guest pass): "Paziņojums nosūtīts" / "Auto nav reģistrēts šajā
  mājā". So it is treated as a lookup: one shared quota unit, a `plate_lookups` row with reason `owner_notice` and
  the SHOWN result (and the result appears in the reporter's export, `GdprExporter::SHOWN_RESULT`). The owner's
  apartment members (approved, not erased) get reason + time + house only (in-app + e-mail, and Web Push for people who opted in
  to "Mans auto", via the `ResidentNotifier` channel list `notify.channels`) — never the reporter, the plate or the note. The note
  (≤ 200 chars, no phone numbers / links / e-mail addresses) is staff-only. Abuse limits: per reporter per hour / day,
  one notice per car + reason per 30-minute cooldown (a repeat inside it is a "+1" and answers the same "sent"), at
  most N notices per car per day across reasons (`PARKING_OWNER_NOTICE_*`). Every notice is audited
  `parking_report.owner_notice` and lands in the report queue.
  **Web Push (0.0.38, PARK-024):** `WebPushChannel` queues `SendUserPush` only when the house switched `push` on, the
  server has VAPID keys, the recipient has a browser subscription and ticked "Mans auto" (`my_car`, opt-in; offered
  only where owner notices are on); quiet hours delay it. The payload is the same title / body / path as the in-app
  record (house, reason, time) — no plate, note, apartment or reporter, and it never goes to the reporter.
- **"Ziņot par pārkāpumu"** (problem report): always the neutral "Paldies, ziņojums nodots" (`plate_lookups.result`
  NULL — no oracle); the same car on the same Riga day merges into one row (owner notices: per reason) with a "+1" per new reporter apartment
  (`parking_report_reporters`, UNIQUE per report + user). Limits per reporter / car / house per day, house photo caps;
  the photo is re-encoded (EXIF/GPS stripped, ≤ 1600 px, private disk) and served only via a 5-minute signed URL +
  step-up to parking_officer / building_admin (`parking_report.photo_view` audited). Reporter identities: visible only
  through the audited "Ziņotāji" action (apartment numbers; `parking_report.reporters` with the reporters as data
  subjects). The queue lists group refs, never plates; "Rādīt numuru" = `RevealService::revealReport` (fresh step-up,
  reason, shared 10/day cap, the car's apartment members as subjects + notice).
- **Manager CSV of the report queue**: 10-minute signed URL + step-up + `ParkingReportPolicy::export` + a per-person
  daily cap (`export_per_day`); generated on demand, never stored; columns = ref, day, category, place, counts,
  status — **no reporter identities, notes or apartments**; the plate only on rows the officer set to "Nodots
  pārvaldniekam" (audited `parking_report.export` with row / plate counts). The permit-list export for the manager
  stays the existing four-eyes ParkingExport (PARK-013); "Pārbaudīt sarakstu" only links to it and shows permit /
  apartment numbers and vehicle aliases, never a plate.
- **Digital guest pass**: one plate per pass for 2 / 4 / 12 / 24 / 48 h (DB CHECK ≤ 48 h), issued by a member who may
  manage the apartment's cars, within house limits (per apartment per month, N active; advisory-locked). Sealed with
  PlateVault (AD = building + `guest_passes` + id) + blind index, re-keyed by `plates:rekey`. "Atrodi caurlaidi"
  answers "Ir viesa caurlaide (līdz HH:MM)" — never the apartment. Officers see refs (`G-…`, the analytics ref) and
  reveal through `RevealService::revealGuestPass` (`guest_pass.reveal`, shared cap, the issuing apartment's members as
  subjects). Passes feed the guest analytics as "pass days" with a source label.
- **Retention** (RetentionTable rows, LV/RU): report photos 90 days and report rows 12 months
  (`prune:parking-reports`), guest passes 90 days after they ended (`prune:guest-passes`), both as `majas_retention`
  (SELECT + DELETE; UPDATE of the photo columns only). **GDPR**: the export lists the person's notices / reports
  (plate they typed, category, day, place / note only for rows they opened) and the passes they issued; erasure
  deletes their "+1" rows, the photos they took, the reporter link + place + note of rows they opened (the row stays as
  house data about the car) and the passes they issued.

## GDPR
Split controllership (CoreDigify = platform accounts; the house = house data) and gate **L-core** (controller,
DPA, published building notice) before any membership. The DPA fields (date, ref, scope) are recorded **only in the
platform panel** (platform_admin + TOTP, PlatformBuildingContext, audited) — CoreDigify is the processor and party to
the Art. 28 DPA, so a building admin cannot open L-core or parking L1 on their own say-so. Section elders see only
their own stairwells in the manage panel (memberships, apartments, disputes, rounds, reports). Self-service export (ZIP), deletion = users tombstone,
"Kas skatīja manus datus". House data export without personal data. Retention commands: `prune:login-tokens`
(1 d; also trusted devices 1 d after expiry), `prune:users`, `prune:audit` (24 months), `prune:exports`. Passkeys
(public key material + a device label) and trusted devices (hash + label) are listed in the self-service export and
deleted on erasure.

## House modules — requests, stairwell log, water losses (round 5)
Three resident modules, each OFF by default and switched on in Iestatījumi › Moduļi (`modules.requests`,
`modules.stairwell_log`, `modules.water`, audited `settings.update`):
- **No free text and no reporter visible to other residents** (PLANNING §5). Residents see structured fields only:
  category / kind, stairwell, place, floor, status, the manager's ticket number + date and the NUMBER of apartments that
  pressed "Arī mani skar" (`house_request_supports`, UNIQUE(request, apartment) — never which). The reporter's note
  (`details`, ≤ 500) and photo are visible to the reporter, building_admin and the elder of that stairwell
  (`HouseRequestPolicy` / `StairwellLogPolicy::viewDetails`); staff talk to residents only through a staff-written LV/RU
  `public_note`. The stairwell log is shown to the residents of THAT stairwell only; the section always comes from the
  approved membership, never from input.
- **Never door-code storage:** a `door_code` request refuses any run of three digits (`DoorCodeGuard`, also on the
  staff note of a code entry); a `code_on_wall` log entry can hold neither text nor a photo (service + DB CHECK).
- **Photos** reuse the sighting hardening (finfo MIME jpeg/png/webp, ≤ 8 MB, ≤ 40 MP, re-encoded JPEG ≤ 1600 px with
  EXIF/GPS stripped), private disk `building/{id}/house/…`, 30 per building per day and 300 MB per building, served only
  by `HousePhotoController` through a 5-minute signed URL + policy. Staff opening someone else's photo is audited
  (`house_photo.view`, subject = reporter → "Kas skatīja manus datus"). A found / lost item's photo reaches the
  stairwell only after an elder / admin confirms it shows no people (`photo_public`, DB CHECK: found / lost only).
- **Gates:** requests and log entries are personal data (reporter, note, photo) and run under gate **L-core** — model
  guards (`CoreGate::assertOpen` on create of requests, "Arī mani skar" rows and log entries) and policies. They are
  treated as house communication within the `core` DPA scope; the DPA / notice masters must say so (GOV-013). Water
  losses are house aggregates from the manager's bill (no personal data, building_admin writes, members read).
- **Manager text:** `HouseRequestService::managerText` produces the LV message with address, categories, stairwells,
  places, floors, apartment counts and dates — never names, apartment numbers, notes or photos.
- **Retention:** `prune:house-photos` (majas_retention; UPDATE on the photo columns only, DELETE on log entries):
  photos 30 days after resolution, stairwell-log entries 12 months after resolution (RetentionTable rows
  `house_photos`, `stairwell_log`). Requests stay as house history. Account erasure clears the user's own notes and
  photos; the structured rows stay pointing at the tombstone. Self-service export lists the user's own requests (with
  their note), "Arī mani skar" marks and log entries. Quotas: 5 requests and 5 log entries per user per day.

## Dependencies (A06)
CI gates every push with `composer audit` (all packages, dev included) and `npm audit --omit=dev`; a red audit
means no image is built. No `config.audit.ignore` entry exists: an advisory is fixed by updating the package.
- **2026-12-10 (0.0.37, FIX-008):** the 0.0.36 run failed only at `composer audit` (advisories published after the
  lock was written). Updated within the existing constraints: laravel/framework 13.37 → 13.46, filament/* 5.10 →
  5.12.5, livewire 4.4.7 → 4.4.12, laravel/mcp 1.1 → 1.4, symfony/* 8.1 → 8.2, guzzlehttp/guzzle 8.2 → 8.7,
  web-auth/webauthn-lib 5.3.9 → 5.3.18 (+ spomky-labs/cbor-php, pki-framework), nesbot/carbon 3.15.2,
  league/csv 9.31, phpunit 13.4.7 / pest 5.4 (dev). Filament 5.12 now asks the model policy before a resource's
  `canEdit()` override, so the platform `BuildingResource` decides edit access in `getEditAuthorizationResponse()`
  (platform_admin) instead of falling through to the house-panel `BuildingPolicy::update`.
- npm: production dependencies have no advisories. `npm audit fix` (no `--force`) updated the build-only tools
  (cross-spawn, fast-uri, serialize-javascript, terser, ws). Accepted: 4 moderate advisories in glob / minimatch
  pulled in by `vite-plugin-pwa` → `workbox-build`. They run only at build time on our own files, never in the
  browser or the server, and the only "fix" is a downgrade of vite-plugin-pwa. Re-check when vite-plugin-pwa updates.

## Reporting a vulnerability
E-mail the platform admin (CoreDigify). Do not open public issues with exploit details.
