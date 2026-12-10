<?php

declare(strict_types=1);

namespace App\Auth;

use App\Enums\LoginTokenPurpose;
use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\Alerts;
use App\Notifications\MagicLoginLink;
use App\Notifications\NoAccountNotice;
use App\Support\Identifiers;
use App\Support\Keys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * E-mail login (PLANNING §4.5, AUTH-001): a magic link `/login/confirm#t=TOKEN` (fragment — never reaches the
 * server log; GET shows a confirm page, POST logs in so mail scanners cannot burn it) plus a 6-digit code in
 * the same mail (iOS PWA cookie jar). Tokens are hashed, single-use and expire in 15 min. The response for an
 * unknown e-mail is identical (its mailbox gets a NoAccountNotice instead of a link). Wrong codes are also counted per account across tokens
 * (10 / 24 h, shared with step-up codes) — after that only the link works.
 */
class MagicLinkService
{
    public static function tokenHash(#[\SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', 'login-token:'.$token, Keys::identifier());
    }

    public static function codeHash(#[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', 'login-code:'.$code, Keys::identifier());
    }

    /**
     * Issue a login link + code for an existing account. Returns nothing the caller could use to tell whether
     * the account exists. An address WITHOUT an account gets a "no account yet — join with the code from your mailbox
     * letter" mail instead (NoAccountNotice, R5): never an account, a link or a code. Logging in never creates an account
     * — only /join (invite code), a team invitation or the platform console do (docs/SECURITY.md "E-mail login").
     */
    public function request(string $email, ?string $ip): void
    {
        $email = mb_strtolower(trim($email));
        $user = User::query()->where('email', $email)->whereNull('anonymised_at')->first();

        if ($user === null) {
            Notification::route('mail', $email)->notify((new NoAccountNotice)->locale(app()->getLocale()));

            return;
        }

        $this->issueFor($user, $ip);
    }

    /**
     * Issue a link + code for a known user (also used to finish an e-mail /join).
     */
    public function issueFor(User $user, ?string $ip): void
    {
        if ($user->email === null) {
            return;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($user, $token, $code, $ip): void {
            // Only the newest link stays usable.
            LoginToken::query()
                ->where('user_id', $user->id)
                ->where('purpose', LoginTokenPurpose::Login->value)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            LoginToken::query()->create([
                'user_id' => $user->id,
                'email_hmac' => Identifiers::emailHmac((string) $user->email),
                'token_hash' => self::tokenHash($token),
                'code_hash' => self::codeHash($code),
                'purpose' => LoginTokenPurpose::Login->value,
                'expires_at' => now()->addMinutes((int) config('majas.magic_link.ttl_minutes', 15)),
                'ip_hmac' => $ip !== null ? Identifiers::ipHmac($ip) : null,
            ]);
        });

        $user->notify((new MagicLoginLink($token, $code))->locale(app()->getLocale()));
    }

    /**
     * Consume a link token (POST /login/confirm). Atomic single use.
     */
    public function consumeToken(#[\SensitiveParameter] string $token): ?User
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $row = LoginToken::query()
            ->where('token_hash', self::tokenHash($token))
            ->where('purpose', LoginTokenPurpose::Login->value)
            ->first();

        if ($row === null || ! $row->isUsable()) {
            return null;
        }

        $claimed = LoginToken::query()->whereKey($row->id)->whereNull('used_at')->update(['used_at' => now()]);

        return $claimed === 1 ? $this->activeUser($row->user_id) : null;
    }

    /**
     * Consume the 6-digit code for an e-mail (POST /login/code). 5 attempts per token.
     */
    public function consumeCode(string $email, #[\SensitiveParameter] string $code): ?User
    {
        $code = (string) preg_replace('/\D/', '', $code);

        if (strlen($code) !== 6) {
            return null;
        }

        $emailHmac = Identifiers::emailHmac($email);

        // Cumulative failures per account ACROSS tokens (a fresh token no longer means 5 fresh guesses): after
        // 10 wrong codes in 24 h only the link in the mail works.
        if (self::codeLoginLocked($emailHmac)) {
            return null;
        }

        $row = LoginToken::query()
            ->where('email_hmac', $emailHmac)
            ->where('purpose', LoginTokenPurpose::Login->value)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($row === null) {
            return null;
        }

        DB::table('login_tokens')->where('id', $row->id)->increment('attempts');
        $row->refresh();

        if ($row->attempts > (int) config('majas.magic_link.code_attempts', 5)) {
            LoginToken::query()->whereKey($row->id)->update(['used_at' => now()]);

            return null;
        }

        if (! hash_equals((string) $row->code_hash, self::codeHash($code))) {
            self::registerCodeFailure($emailHmac);

            return null;
        }

        $claimed = LoginToken::query()->whereKey($row->id)->whereNull('used_at')->update(['used_at' => now()]);

        return $claimed === 1 ? $this->activeUser($row->user_id) : null;
    }

    /**
     * True when this account has used up its wrong-code budget (default 10 per 24 h) — shared by e-mail login
     * codes and step-up codes, so the two paths cannot be combined into a bigger guessing budget.
     */
    public static function codeLoginLocked(string $emailHmac): bool
    {
        return RateLimiter::tooManyAttempts(self::failureKey($emailHmac), (int) config('majas.magic_link.code_failures_per_day', 10));
    }

    public static function registerCodeFailure(string $emailHmac): void
    {
        $key = self::failureKey($emailHmac);
        $limit = (int) config('majas.magic_link.code_failures_per_day', 10);
        RateLimiter::hit($key, 86400);

        if (RateLimiter::attempts($key) === $limit) {
            // Count-only platform alert (never the e-mail, its HMAC or an IP).
            app(Alerts::class)->platform('login-code-failures', 'day', $limit, $limit);
        }
    }

    private static function failureKey(string $emailHmac): string
    {
        return 'login-code-fail:'.$emailHmac;
    }

    private function activeUser(?int $id): ?User
    {
        if ($id === null) {
            return null;
        }

        $user = User::query()->find($id);

        return $user !== null && ! $user->isTombstone() ? $user : null;
    }
}
