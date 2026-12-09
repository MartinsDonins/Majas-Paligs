<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Session guard with a fixed `__Host-` prefixed remember cookie: sibling *.coredigify.com sites cannot toss it
 * (PLANNING §4.1). Laravel's default name embeds the guard name + class hash.
 */
final class RememberCookieGuard extends SessionGuard
{
    public const COOKIE = '__Host-mp_remember';

    public function getRecallerName(): string
    {
        return self::COOKIE;
    }

    /**
     * Issue this device's remember cookie again after the account's remember token was rotated by the person's OWN
     * credential change (SessionEpoch::bump), and store the session's password binding for Filament's
     * AuthenticateSession. Every other device keeps the old, now refused, cookie.
     */
    public function requeueRecaller(Authenticatable $user): void
    {
        $this->queueRecallerCookie($user);
        $this->session->put('password_hash_'.$this->name, $this->hashPasswordForCookie($user->getAuthPassword()));
    }
}
