<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores / removes the current browser's Web Push subscription (UI-006). The browser's PushSubscription.toJSON() is
 * passed as a Livewire ACTION ARGUMENT (never a component property, so it is never in a snapshot), validated
 * (allow-listed https push host, base64url P-256 key of 65 bytes, 16-byte auth secret) and stored as APP_KEY
 * ciphertext. One row per browser (endpoint hash); at most config('webpush.max_subscriptions_per_user') per person.
 */
final class PushSubscriptionService
{
    /**
     * @param  array<string, mixed>  $subscription  PushSubscription.toJSON(): {endpoint, keys: {p256dh, auth}}
     *
     * @throws ValidationException
     */
    public function subscribe(User $user, array $subscription, ?string $deviceLabel = null, string $encoding = 'aes128gcm'): PushSubscription
    {
        $endpoint = is_string($subscription['endpoint'] ?? null) ? $subscription['endpoint'] : '';
        $keys = is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
        $p256dh = is_string($keys['p256dh'] ?? null) ? $keys['p256dh'] : '';
        $auth = is_string($keys['auth'] ?? null) ? $keys['auth'] : '';

        if (! PushEndpointPolicy::allowed($endpoint) || ! self::base64UrlBytes($p256dh, 65) || ! self::base64UrlBytes($auth, 16)
            || ! in_array($encoding, ['aes128gcm', 'aesgcm'], true) || $user->isTombstone()) {
            throw ValidationException::withMessages(['push' => __('comms.push.subscribe_failed')]);
        }

        $label = $deviceLabel !== null ? mb_substr(trim(strip_tags($deviceLabel)), 0, 60) : null;
        $hash = PushSubscription::hashEndpoint($endpoint);

        return DB::transaction(function () use ($user, $endpoint, $p256dh, $auth, $encoding, $label, $hash): PushSubscription {
            // A browser moves to the account that is signed in on it now.
            PushSubscription::query()->where('endpoint_hash', $hash)->where('user_id', '!=', $user->id)->delete();

            $row = PushSubscription::query()->firstOrNew(['endpoint_hash' => $hash]);
            $row->forceFill([
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => $p256dh,
                'auth_token' => $auth,
                'content_encoding' => $encoding,
                'device_label' => $label === '' ? null : $label,
                'failures' => 0,
            ])->save();

            $max = max(1, (int) config('webpush.max_subscriptions_per_user', 5));
            $keep = PushSubscription::query()->where('user_id', $user->id)->orderByDesc('updated_at')->orderByDesc('id')->limit($max)->pluck('id');
            PushSubscription::query()->where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

            return $row;
        });
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        PushSubscription::query()->where('user_id', $user->id)->where('endpoint_hash', PushSubscription::hashEndpoint($endpoint))->delete();
    }

    public function unsubscribeById(User $user, int $id): void
    {
        PushSubscription::query()->where('user_id', $user->id)->whereKey($id)->delete();
    }

    private static function base64UrlBytes(string $value, int $bytes): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $value) !== 1) {
            return false;
        }

        $decoded = base64_decode(strtr(rtrim($value, '='), '-_', '+/'), true);

        return $decoded !== false && strlen($decoded) === $bytes;
    }
}
