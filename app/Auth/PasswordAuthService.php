<?php

declare(strict_types=1);

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\SecurityChangedNotice;
use App\Support\Identifiers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * E-mail + password login and password changes (AUTH-007, ADR 0009). Shaped like the PIN login (PinAuthService):
 *
 * Blocking limiters, in order: IP (20 wrong / h, IPv6 by /64; drives the calm cooldown screen) → account (5 wrong →
 * 15-min cooldown; 10 wrong in 24 h → password login of that account stops for the rest of the 24 h, count-only
 * platform alert). The platform-wide `password-global` monitor is ALERT-ONLY: it never refuses a login. Only the
 * PASSWORD way in is limited — the e-mail code, the PIN and passkeys of that account keep working, so nobody can lock
 * a resident out by typing wrong passwords for their e-mail.
 *
 * One answer for every failure kind: unknown e-mail, erased account, no password set, unverified e-mail, wrong
 * password, account in cooldown — the same `failed` result after the same Argon2id work (dummy verify).
 */
class PasswordAuthService
{
    public function __construct(
        private readonly PasswordHasher $hasher,
        private readonly Alerts $alerts,
    ) {}

    public function attempt(string $email, #[\SensitiveParameter] string $password, string $ip): PinLoginResult
    {
        $cfg = (array) config('majas.password');
        $ipKey = 'pw-ip:'.Identifiers::ipBucket($ip);

        // Over-long input never reaches Argon2id (CPU / memory guard); counts like any wrong password.
        if (mb_strlen($password, 'UTF-8') > (int) $cfg['max_length']) {
            $password = mb_substr($password, 0, (int) $cfg['max_length'], 'UTF-8');
        }

        // 1. IP limiter (the only thing that may show the cooldown screen).
        if (RateLimiter::tooManyAttempts($ipKey, (int) $cfg['ip_per_hour'])) {
            $this->hasher->dummyVerify($password);

            return PinLoginResult::cooldown();
        }

        $email = mb_strtolower(trim($email));
        $user = $email === '' ? null : User::query()->where('email', $email)->whereNull('anonymised_at')->first();

        // Unknown e-mail, no password, or an e-mail never proven by a link / code: IP limiter + global monitor only.
        if ($user === null || $user->password_hash === null || $user->email_verified_at === null) {
            $this->hasher->dummyVerify($password);
            RateLimiter::hit($ipKey, 3600);
            $this->monitorGlobal(unknown: $user === null);

            return PinLoginResult::failed();
        }

        $accountKey = self::accountKey($user);
        $dayKey = self::dayKey($user);

        // 2. Account limiter — an attempt against an account in cooldown never feeds its counters again.
        if (RateLimiter::tooManyAttempts($accountKey, (int) $cfg['account_cooldown_after'])
            || RateLimiter::tooManyAttempts($dayKey, (int) $cfg['account_daily_lock_after'])) {
            $this->hasher->dummyVerify($password);
            RateLimiter::hit($ipKey, 3600);
            $this->monitorGlobal(unknown: false);

            return PinLoginResult::failed();
        }

        if ($this->hasher->verify($password, $user->password_hash)) {
            RateLimiter::clear($accountKey);

            if ($this->hasher->needsRehash($user->password_hash)) {
                $user->forceFill(['password_hash' => $this->hasher->hash($password)])->save();
            }

            return PinLoginResult::success($user);
        }

        RateLimiter::hit($ipKey, 3600);
        RateLimiter::hit($accountKey, (int) $cfg['account_cooldown_minutes'] * 60);
        RateLimiter::hit($dayKey, 86400);

        if (RateLimiter::attempts($dayKey) === (int) $cfg['account_daily_lock_after']) {
            // Count-only alert (never the e-mail, its HMAC or an IP) + the account's own audit trail.
            AuditLogger::record('password.locked', $user, [(int) $user->id], platform: true, actorRole: 'system', actorUserId: null);
            $this->alerts->platform('password-account-lock', 'day', 1, 1);
        }

        $this->monitorGlobal(unknown: false);

        return PinLoginResult::failed();
    }

    /**
     * Minutes until this device / IP may try again (the cooldown screen).
     */
    public function cooldownMinutes(string $ip): int
    {
        return max(1, (int) ceil(RateLimiter::availableIn('pw-ip:'.Identifiers::ipBucket($ip)) / 60));
    }

    /**
     * Validate a new password for $user (length + WeakPasswordRule + confirmation).
     *
     * @throws ValidationException
     */
    public function validateNew(User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation, string $field = 'password'): void
    {
        Validator::make(
            [$field => $password, $field.'_confirmation' => $confirmation],
            [$field => ['required', 'string', 'confirmed', new WeakPasswordRule($user->email)]],
            [
                $field.'.required' => __('auth.password.too_short', ['min' => WeakPasswordRule::min()]),
                $field.'.confirmed' => __('auth.password.mismatch'),
            ],
        )->validate();
    }

    /**
     * Set (or replace) the password. Every credential change ends the account's OTHER sessions, remember cookies and
     * trusted devices (SessionEpoch::bump); this device stays signed in (and remembered, if it was). Audited on the
     * platform chain and mailed to the account.
     *
     * @param  string  $actor  'self' (Ieeja un drošība), 'reset' (e-mailed link)
     */
    public function set(User $user, #[\SensitiveParameter] string $password, string $actor): void
    {
        $had = $user->password_hash !== null;

        $user->forceFill([
            'password_hash' => $this->hasher->hash($password),
            'password_set_at' => now(),
        ])->save();

        RateLimiter::clear(self::accountKey($user));
        RateLimiter::clear(self::dayKey($user));

        SessionEpoch::bump($user);
        $this->keepThisDevice($user);

        $action = $actor === 'reset' ? 'account.password_reset' : ($had ? 'account.password_changed' : 'account.password_set');
        AuditLogger::record($action, $user, [(int) $user->id], platform: true, actorRole: 'self', actorUserId: (int) $user->id);
        $user->notify(new SecurityChangedNotice($had ? 'password_changed' : 'password_set'));
    }

    /**
     * Remove the password (back to the e-mail code / PIN / passkey). Same epoch / audit / mail as a change.
     */
    public function remove(User $user): void
    {
        if ($user->password_hash === null) {
            return;
        }

        $user->forceFill(['password_hash' => null, 'password_set_at' => null])->save();
        SessionEpoch::bump($user);
        $this->keepThisDevice($user);

        AuditLogger::record('account.password_removed', $user, [(int) $user->id], platform: true, actorRole: 'self', actorUserId: (int) $user->id);
        $user->notify(new SecurityChangedNotice('password_removed'));
    }

    /**
     * The epoch bump rotated the remember token: when THIS device is signed in as $user and carries the remember
     * cookie, issue it again with the new token, so the person who changed the password is not signed out here when
     * the session idles out (every other device is).
     */
    private function keepThisDevice(User $user): void
    {
        if (! app()->bound('request') || (int) Auth::guard('web')->id() !== (int) $user->id) {
            return;
        }

        $guard = Auth::guard('web');
        if ($guard instanceof RememberCookieGuard && request()->cookies->has(RememberCookieGuard::COOKIE)) {
            $guard->requeueRecaller($user);
        }
    }

    private static function accountKey(User $user): string
    {
        return 'pw-account:'.$user->id;
    }

    private static function dayKey(User $user): string
    {
        return 'pw-account-day:'.$user->id;
    }

    /**
     * Alert-only platform monitor (never blocks).
     */
    private function monitorGlobal(bool $unknown): void
    {
        $cfg = (array) config('majas.password');
        $hour = now()->format('YmdH');

        $failed = $this->bump("pw-global:failed:{$hour}");
        if ($failed === (int) $cfg['global_failed_alert_per_hour']) {
            $this->alerts->platform('password-global', 'hour', $failed, (int) $cfg['global_failed_alert_per_hour']);
        }

        if ($unknown) {
            $count = $this->bump("pw-global:unknown:{$hour}");
            if ($count === (int) $cfg['global_unknown_alert_per_hour']) {
                $this->alerts->platform('password-global-unknown', 'hour', $count, (int) $cfg['global_unknown_alert_per_hour']);
            }
        }
    }

    private function bump(string $key): int
    {
        Cache::add($key, 0, now()->addHours(2));

        return (int) Cache::increment($key);
    }
}
