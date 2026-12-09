<?php

declare(strict_types=1);

namespace App\Auth;

use App\Enums\LoginTokenPurpose;
use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\PasswordResetLink;
use App\Support\Identifiers;
use App\Support\Keys;
use Illuminate\Support\Facades\DB;

/**
 * "Aizmirsu paroli" / "Iestatiet paroli" (AUTH-007, ADR 0009): a one-time link `/login/reset#t=TOKEN` — the token is in
 * the URL FRAGMENT like the magic link, so it never reaches the server log, nginx, GlitchTip or a Referer. Only an
 * HMAC of the token is stored (login_tokens, purpose `password_reset`), it is single use, expires after 60 minutes,
 * and a newer link ends the older ones. The answer to a request is the same for known and unknown e-mails.
 *
 * Opening the link proves the mailbox exactly like a magic link does, so finishing a reset also signs the person in
 * (LoginCompleter, method `email_reset`) — a password adds no new recovery path next to the e-mail login.
 */
class PasswordResetService
{
    public static function tokenHash(#[\SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', 'password-reset:'.$token, Keys::identifier());
    }

    /**
     * Request from the "Aizmirsu paroli" page: sends a link only to an existing, not erased account.
     */
    public function request(string $email, ?string $ip): void
    {
        $email = mb_strtolower(trim($email));
        $user = User::query()->where('email', $email)->whereNull('anonymised_at')->first();

        if ($user !== null) {
            $this->issueFor($user, $ip, setup: false);
        }
    }

    /**
     * Issue a link for a known account (also `majas:platform-admin` / `majas:password-link`: "set your password").
     * Returns false when the account has no e-mail. The token is never returned or printed.
     */
    public function issueFor(User $user, ?string $ip, bool $setup): bool
    {
        if ($user->email === null || $user->isTombstone()) {
            return false;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        DB::transaction(function () use ($user, $token, $ip): void {
            LoginToken::query()
                ->where('user_id', $user->id)
                ->where('purpose', LoginTokenPurpose::PasswordReset->value)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            LoginToken::query()->create([
                'user_id' => $user->id,
                'email_hmac' => Identifiers::emailHmac((string) $user->email),
                'token_hash' => self::tokenHash($token),
                'purpose' => LoginTokenPurpose::PasswordReset->value,
                'expires_at' => now()->addMinutes(self::ttlMinutes()),
                'ip_hmac' => $ip !== null ? Identifiers::ipHmac($ip) : null,
            ]);
        });

        $user->notify((new PasswordResetLink($token, $setup))->locale($user->preferredLocale()));

        return true;
    }

    /**
     * The still usable reset row for a link token (does NOT use it up — the page only opens).
     */
    public function find(#[\SensitiveParameter] string $token): ?LoginToken
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        return $this->usable(self::tokenHash($token));
    }

    /**
     * The still usable reset row for a stored token HMAC (the page remembers only the HMAC in the session).
     */
    public function usable(string $tokenHash): ?LoginToken
    {
        $row = LoginToken::query()
            ->where('token_hash', $tokenHash)
            ->where('purpose', LoginTokenPurpose::PasswordReset->value)
            ->first();

        return $row !== null && $row->isUsable() ? $row : null;
    }

    /**
     * Use the link up (atomic, single use) and return its account, or null when it was used / expired meanwhile.
     */
    public function consume(string $tokenHash): ?User
    {
        $row = $this->usable($tokenHash);

        if ($row === null || $row->user_id === null) {
            return null;
        }

        $claimed = LoginToken::query()->whereKey($row->id)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }

        $user = User::query()->find($row->user_id);

        return $user !== null && ! $user->isTombstone() && $user->email !== null ? $user : null;
    }

    public static function ttlMinutes(): int
    {
        return (int) config('majas.password.reset_ttl_minutes', 60);
    }
}
