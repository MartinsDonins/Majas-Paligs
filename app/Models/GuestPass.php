<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\Bytea;
use App\Gdpr\GuardedByParkingGate;
use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Digital guest pass (round 5, PARK-022): an apartment lets one plate park for 2 / 4 / 12 / 24 / 48 hours. Plate as
 * PlateVault ciphertext (AD table `guest_passes`) + blind index. The issuing apartment sees its own passes; "Atrodi
 * caurlaidi" answers only "Ir viesa caurlaide (līdz HH:MM)"; officers / admins see the list with refs and reveal a
 * plate through RevealService. Pruned 90 days after it ended (prune:guest-passes).
 *
 * @property string $id
 * @property int $building_id
 * @property int $apartment_id
 * @property int|null $issued_by
 * @property string $plate_ciphertext
 * @property string $plate_bidx
 * @property int $plate_key_version
 * @property int $hours
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $ended_at
 * @property int|null $ended_by
 * @property CarbonImmutable $created_at
 * @property-read Apartment $apartment
 */
class GuestPass extends Model
{
    use BelongsToBuilding;
    use GuardedByParkingGate;
    use HasUlids;

    public const UPDATED_AT = null;

    public const HOURS = [2, 4, 12, 24, 48];

    protected $fillable = [
        'id', 'building_id', 'apartment_id', 'issued_by', 'plate_ciphertext', 'plate_bidx', 'plate_key_version', 'hours',
        'starts_at', 'ends_at', 'ended_at', 'ended_by',
    ];

    protected $hidden = ['plate_ciphertext', 'plate_bidx'];

    protected function casts(): array
    {
        return [
            'plate_ciphertext' => Bytea::class,
            'plate_bidx' => Bytea::class,
            'plate_key_version' => 'integer',
            'hours' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Valid right now: started, not past its end, not ended early.
     *
     * @param  Builder<GuestPass>  $query
     * @return Builder<GuestPass>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('guest_passes.ended_at')
            ->where('guest_passes.starts_at', '<=', now())
            ->where('guest_passes.ends_at', '>', now());
    }

    /** @return BelongsTo<Apartment, $this> */
    public function apartment(): BelongsTo
    {
        return $this->belongsTo(Apartment::class);
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $this->ended_at === null && $this->starts_at->lessThanOrEqualTo($now) && $this->ends_at->greaterThan($now);
    }

    /**
     * When the pass stopped (or will stop) being valid.
     */
    public function endsEffectively(): CarbonImmutable
    {
        return $this->ended_at !== null && $this->ended_at->lessThan($this->ends_at) ? $this->ended_at : $this->ends_at;
    }
}
