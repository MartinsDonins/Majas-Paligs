<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

/**
 * VAPID keys from config/webpush.php (env WEBPUSH_VAPID_PUBLIC_KEY / _PRIVATE_KEY / _SUBJECT, docs/SECURITY.md).
 * Missing or malformed keys switch Web Push OFF for the whole platform (the settings page explains it); nothing
 * crashes and nothing is queued.
 */
final class VapidConfig
{
    public static function enabled(): bool
    {
        $public = (string) config('webpush.vapid.public_key', '');
        $private = (string) config('webpush.vapid.private_key', '');
        $subject = (string) config('webpush.vapid.subject', '');

        // Base64url: uncompressed P-256 public key = 65 bytes (87 chars), private scalar = 32 bytes (43 chars).
        return preg_match('/^[A-Za-z0-9_-]{87}$/', $public) === 1
            && preg_match('/^[A-Za-z0-9_-]{43}$/', $private) === 1
            && (str_starts_with($subject, 'mailto:') || str_starts_with($subject, 'https://'));
    }

    public static function publicKey(): ?string
    {
        return self::enabled() ? (string) config('webpush.vapid.public_key') : null;
    }

    /**
     * @return array{VAPID: array{subject: string, publicKey: string, privateKey: string}}
     */
    public static function auth(): array
    {
        return ['VAPID' => [
            'subject' => (string) config('webpush.vapid.subject'),
            'publicKey' => (string) config('webpush.vapid.public_key'),
            'privateKey' => (string) config('webpush.vapid.private_key'),
        ]];
    }
}
