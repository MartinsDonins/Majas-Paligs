<?php

declare(strict_types=1);

/*
 * Web Push (UI-006, round 5). VAPID keys identify this server to the browsers' push services (RFC 8292).
 * Generate once with `php artisan majas:vapid-keys` (prints) or `--write` (local .env only). Production values live
 * only in Coolify. Without valid keys Web Push is OFF (the settings page says so) — nothing crashes.
 * The private key signs every push request: escrow it like the other keys (docs/SECURITY.md). Rotating it makes
 * every browser subscription invalid (people turn notifications on again).
 */
return [
    'vapid' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY', ''),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY', ''),
        // mailto: or https: contact the push service can reach if this server misbehaves (no personal address).
        'subject' => env('WEBPUSH_VAPID_SUBJECT', ''),
    ],

    // SSRF allow-list: the only hosts a subscription endpoint may point at (PushEndpointPolicy).
    'allowed_hosts' => [
        'fcm.googleapis.com',
        'android.googleapis.com',
        'updates.push.services.mozilla.com',
        '*.push.services.mozilla.com',
        'web.push.apple.com',
        '*.push.apple.com',
        '*.notify.windows.com',
    ],

    // Per person: at most this many browsers (the oldest subscription is replaced).
    'max_subscriptions_per_user' => 5,
];
