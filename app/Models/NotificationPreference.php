<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PushCategory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a person wants to receive (UI-006): push categories (opt-in, empty by default), quiet hours (minutes after
 * midnight, Europe/Riga) and the optional e-mail digest. Platform account data, one row per user.
 *
 * @property int $user_id
 * @property list<string> $categories
 * @property int|null $quiet_from
 * @property int|null $quiet_to
 * @property bool $email_digest
 * @property CarbonImmutable|null $digest_sent_at
 */
class NotificationPreference extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'categories', 'quiet_from', 'quiet_to', 'email_digest', 'digest_sent_at'];

    protected $attributes = ['categories' => '[]', 'email_digest' => false];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'categories' => 'array',
            'quiet_from' => 'integer',
            'quiet_to' => 'integer',
            'email_digest' => 'boolean',
            'digest_sent_at' => 'immutable_datetime',
        ];
    }

    public static function for(User $user): self
    {
        return self::query()->find($user->id) ?? new self(['user_id' => $user->id, 'categories' => []]);
    }

    public function wants(PushCategory $category): bool
    {
        return in_array($category->value, $this->categories, true);
    }

    /**
     * When a message created at $now may be shown: $now, or the end of the quiet hours (Europe/Riga).
     */
    public function deliverAt(CarbonImmutable $now): CarbonImmutable
    {
        if ($this->quiet_from === null || $this->quiet_to === null || $this->quiet_from === $this->quiet_to) {
            return $now;
        }

        $local = $now->setTimezone('Europe/Riga');
        $minute = $local->hour * 60 + $local->minute;
        $from = $this->quiet_from;
        $to = $this->quiet_to;

        $quiet = $from < $to ? ($minute >= $from && $minute < $to) : ($minute >= $from || $minute < $to);
        if (! $quiet) {
            return $now;
        }

        $end = $local->startOfDay()->addMinutes($to);
        if ($end->lessThanOrEqualTo($local)) {
            $end = $end->addDay();
        }

        return $end->setTimezone('UTC');
    }
}
