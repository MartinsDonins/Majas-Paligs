<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

/**
 * The server POSTs to a URL the browser gave us, so the endpoint is an SSRF vector: only https URLs of the known
 * browser push services are accepted (config webpush.allowed_hosts — FCM, Mozilla autopush, Apple, Microsoft WNS),
 * no credentials, no port other than 443, at most 1000 characters.
 */
final class PushEndpointPolicy
{
    public static function allowed(string $endpoint): bool
    {
        if (strlen($endpoint) > 1000 || ! str_starts_with($endpoint, 'https://')) {
            return false;
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        foreach ((array) config('webpush.allowed_hosts', []) as $allowed) {
            $allowed = strtolower((string) $allowed);
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }
}
