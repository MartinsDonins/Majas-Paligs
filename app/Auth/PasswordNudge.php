<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;

/**
 * AUTH-008 (R5): after a login WITHOUT a password (e-mail link / code, PIN, passkey), an account that could use a
 * password — a verified e-mail (a password signs in with the e-mail, ADR 0009 §2) and none set yet — sees one calm,
 * dismissible banner "Iestatiet paroli, lai turpmāk ieietu ātrāk" → "Ieeja un drošība". Once per login (session flag);
 * "Nerādīt vairs" is remembered for the account (users.password_nudge_dismissed_at); setting a password ends it too.
 * PIN-only accounts never see it (they cannot set a password). Shown in the resident shell (layouts/app), not as a
 * redirect, so it never stands between the person and the page they came for.
 */
final class PasswordNudge
{
    public const SESSION_KEY = 'mp.password_nudge';

    /** Login methods that already used the password (or just set one): no nudge. */
    private const PASSWORD_METHODS = ['password', 'email_reset'];

    public static function eligible(User $user): bool
    {
        return $user->email !== null
            && $user->email_verified_at !== null
            && ! $user->hasPassword()
            && $user->password_nudge_dismissed_at === null
            && ! $user->isTombstone();
    }

    /**
     * Called by LoginCompleter after every login.
     */
    public static function afterLogin(User $user, string $method): void
    {
        if (! in_array($method, self::PASSWORD_METHODS, true) && self::eligible($user)) {
            session()->put(self::SESSION_KEY, (int) $user->id);
        } else {
            session()->forget(self::SESSION_KEY);
        }
    }

    public static function visible(?User $user): bool
    {
        return $user instanceof User
            && session(self::SESSION_KEY) === (int) $user->id
            && ! request()->routeIs('me.security')
            && self::eligible($user);
    }

    public static function dismiss(User $user): void
    {
        session()->forget(self::SESSION_KEY);
        if ($user->password_nudge_dismissed_at === null) {
            $user->forceFill(['password_nudge_dismissed_at' => now()])->save();
        }
    }
}
