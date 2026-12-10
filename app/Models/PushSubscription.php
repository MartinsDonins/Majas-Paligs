<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser's Web Push subscription (UI-006). Platform account data (no building): endpoint and keys only as
 * APP_KEY ciphertext; `endpoint_hash` (SHA-256) keeps one row per browser. Deleted when the push service answers
 * 404 / 410, when the person turns notifications off on that phone, and on account erasure.
 *
 * @property int $id
 * @property int $user_id
 * @property string $endpoint_hash
 * @property string $endpoint
 * @property string $public_key
 * @property string $auth_token
 * @property string $content_encoding
 * @property string|null $device_label
 * @property int $failures
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable $created_at
 */
class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token', 'content_encoding', 'device_label', 'failures', 'last_success_at'];

    protected $hidden = ['endpoint', 'public_key', 'auth_token', 'endpoint_hash'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'endpoint' => 'encrypted',
            'public_key' => 'encrypted',
            'auth_token' => 'encrypted',
            'failures' => 'integer',
            'last_success_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
