<?php

declare(strict_types=1);

namespace App\Models;

use App\Gdpr\CoreGate;
use App\Tenancy\BelongsToBuilding;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The vote of ONE apartment in a poll (UNIQUE poll + apartment). Only counts per option are ever shown;
 * `voted_by_user_id` exists for the voter's own export / erasure and is nulled 30 days after the poll ended.
 * House data with a person behind it → written only with gate L-core open (model guard).
 *
 * @property int $id
 * @property int $building_id
 * @property string $poll_id
 * @property int $option_id
 * @property int $apartment_id
 * @property int|null $voted_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PollVote extends Model
{
    use BelongsToBuilding;

    protected $fillable = ['building_id', 'poll_id', 'option_id', 'apartment_id', 'voted_by_user_id'];

    protected static function booted(): void
    {
        static::saving(static function (): void {
            CoreGate::assertOpen(CurrentBuilding::get());
        });
    }

    protected function casts(): array
    {
        return [
            'option_id' => 'integer',
            'apartment_id' => 'integer',
            'voted_by_user_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Poll, $this> */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class);
    }

    /** @return BelongsTo<PollOption, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(PollOption::class, 'option_id');
    }
}
