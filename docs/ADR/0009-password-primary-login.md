# ADR 0009 — E-mail + password as the primary way in

- Status: accepted (AUTH-007, round 4)
- Supersedes: ADR 0005 "Passwords … are out" (context paragraph). The invite code, e-mail code, PIN and passkeys stay.
- Amends: ADR 0006 (a password login on a trusted device asks an administrator for nothing else).

## Context
Owner request (2026-12-09): "a normal login with a user name and password — the code from the mailbox only as the
alternative". Waiting for an e-mail code at every login is slow on a phone (switch to the mail app, copy, come back), and
administrators who work from a computer every day expect a password manager to fill the form. The mailbox letter
(invite code, "Mans PIN" card) is still the root of trust for "lives in apartment N" and the way in for residents
without e-mail.

## Decision
1. **`/login` shows e-mail + password first** (show / hide toggle, "Atcerēties šo telefonu" — ticked by default on a
   phone / tablet only, "Atcerēties šo datoru" unticked on a computer since R5 —, "Aizmirsu paroli"). Under
   "Citi veidi", clearly secondary: e-mail code (`/login/email`), apartment code + PIN from the mailbox letter
   (`/login/pin`), passkey ("Ieiet ar pirkstu / Face ID", also in the e-mail field's autofill). `/join` is unchanged.
   The form is a native POST to `/login/password`: password managers fill and save it, it works without JavaScript,
   and the password is never a Livewire property / snapshot. An expired CSRF token on it (a tab or the installed app
   left open) returns to `/login` with the e-mail kept and a calm note, not the generic 419 page. The show / hide
   toggle is a 48 px text button under the field ("Rādīt / Slēpt"), never icon-only (DESIGN-SYSTEM §10).
2. **Storage**: `users.password_hash` (Argon2id through Laravel hashing, cost from `MAJAS_ARGON_*` like the PIN;
   rehashed on login when the cost changes) + `users.password_set_at`. A password signs in with the **e-mail**, so it
   needs an e-mail proven by a link / code; PIN-only accounts cannot set one.
3. **Policy** (`WeakPasswordRule`): 10–128 characters; refused: fewer than 5 different characters, keyboard /
   alphabet / digit runs (LV and RU keyboards too), the bundled offline deny-list `resources/data/common-passwords.txt`
   (whole password and its core: leading / trailing digits and symbols removed, `@`→a, `0`→o …), the account's own
   e-mail name and the product / house names. **No online lookup** (Have I Been Pwned): a password, or a hash prefix of
   it, never leaves the server.
4. **Limiters and answers** (`PasswordAuthService`, same shape as the PIN login): blocking per IP (20 wrong / h, IPv6
   by /64 — the only thing that shows the calm cooldown message) and per account (5 wrong → 15-min cooldown; 10 wrong in
   24 h → password login of that account stops for the rest of the window, audited `password.locked`, count-only
   platform alert). The platform-wide monitor is **alert-only** (`password-global`, `password-global-unknown`). Unknown
   e-mail, erased account, no password, unverified e-mail, wrong password and an account in cooldown get **the same
   answer after the same Argon2id work** (one verify against a dummy hash that is made once per cost setting and kept
   in the cache — never a fresh hash per request). Only the password way in is limited — the e-mail code, PIN and
   passkeys of that account keep working, so typing wrong passwords for someone's e-mail cannot lock them out. A route
   throttle (`login-password`, 40 / 15 min per IP) guards the Argon2id endpoint itself.
5. **What a password login proves**: the same weight as an e-mail code. It satisfies the `any` step-up level (section
   elders) for the normal window, never `mfa` or `strong`: a password is not a second factor. It does not verify the
   e-mail. For the MFA roles (platform_admin, building_admin, parking_officer) it counts for nothing beyond the login
   itself: in particular it is never the first-factor proof for enrolling their FIRST passkey / authenticator
   (`StepUpService::mayAddFactor`) — a phished password alone must not be able to add the attacker's passkey and open
   the panels; such an account proves the mailbox once (e-mail code) before its first second factor. Administrators keep passkey / TOTP + the 30-day trusted device (security review decision for roles that can
   reveal plate → apartment); **on a trusted device a password login asks for nothing else** — no step-up (the trusted
   device is adopted) and no passkey offer.
6. **Changing the password** ("Ieeja un drošība" → Parole: set / change / remove) needs a fresh step-up
   (`StepUpService::mayChangePassword`): a passkey / TOTP of THIS session when the account has a second factor (a trusted
   device is not enough — like every change of how an account signs in), otherwise an e-mail code or an e-mail / password
   login of this session. Every change bumps the session epoch: all **other** sessions, remember cookies and trusted
   devices end; this device stays signed in and, if it was remembered, its remember cookie is re-issued
   (`RememberCookieGuard::requeueRecaller`). Audited on the platform chain (`account.password_set|changed|removed|reset`)
   and mailed to the account.
7. **Reset / first password by e-mail link** `/login/reset#t=TOKEN` (`PasswordResetService`): the token is in the URL
   **fragment** like the magic link (never in a server log, nginx, GlitchTip or a Referer), stored only as an HMAC in
   `login_tokens` (purpose `password_reset`), single use, 60 minutes, a newer link ends the older ones. "Aizmirsu paroli"
   answers known and unknown addresses the same way and shares the e-mail login's mail budgets (3 per address / 15 min,
   10 per IP / h). The page keeps only the token HMAC in the session (reload / LV-RU toggle), validates the new password
   **before** using the link up, then signs the person in — opening the mail proves the mailbox exactly like a magic link,
   so a password adds no new recovery path.
8. **Console**: `majas:platform-admin <email>` additionally e-mails a "set your password" link while the account has no
   password (`--no-password-link` to skip; scripts re-run the command). `majas:password-link <email>` sends a new link for
   support. No password is ever accepted on the command line, and no link or token is printed or logged.
9. **Remember-me**: `User::getAuthPassword()` stays the stable `passwordless:{id}` value even when a password is set.
   Laravel binds the remember cookie and Filament's `AuthenticateSession` to an HMAC of that value; keeping it stable
   means a password change never signs the person out of the panel in their own session, while every other device still
   ends through the epoch bump + remember-token rotation. Tested for accounts with and without a password.

## Trade-offs
- A password can be phished or reused elsewhere; an e-mail code cannot be reused. Mitigations: the deny-list, the
  limiters, administrators still need a passkey / TOTP (or a device they trusted after one) for anything that reveals
  personal data, every change is mailed, and passkeys stay one tap away under "Citi veidi".
- Reset by e-mail means the mailbox remains the master key — as it already was with the magic link. No security
  questions, no SMS.
- The offline deny-list is smaller than HIBP's corpus; we accept that rather than send hash prefixes of residents'
  passwords to a third party.
- A password change ends all trusted devices (they are bound to the epoch, ADR 0006): an administrator re-trusts the
  device once after the change.
- An administrator without any second factor yet still needs one e-mail code before the first passkey (the password
  does not count there) — one extra step once, in exchange for "a password alone never opens a panel".

## Consequences
- New columns `users.password_hash`, `users.password_set_at`; `login_tokens.purpose` += `password_reset`. In the GDPR
  export as `has_password` / `password_set_at` (never the hash); nulled on erasure; hidden on the model; MCP and log
  redaction key lists include it.
- Tests: `Feature/Auth/PasswordLoginTest`, `Feature/Auth/PasswordResetTest`, `Unit/WeakPasswordRuleTest`,
  `Browser/PasswordLoginSmokeTest`. Browser tests that use the e-mail code start on `/login/email`.
