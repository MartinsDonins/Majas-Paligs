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
 * "Arī mani skar / Меня тоже касается" — one row per (request, apartment), idempotent (UNIQUE). Residents only ever
 * see the COUNT; the apartment ids stay with staff. Model guard: gate L-core must be open.
 *
 * @property int $id
 * @property int $building_id
 * @property string $house_request_id
 * @property int $apartment_id
 * @property int|null $user_id
 * @property CarbonImmutable $created_at
 * @property-read HouseRequest $request
 */
class HouseRequestSupport extends Model
{
    use BelongsToBuilding;

    public const UPDATED_AT = null;

    protected $fillable = ['building_id', 'house_request_id', 'apartment_id', 'user_id'];

    protected static function booted(): void
    {
        static::creating(static function (self $support): void {
            CoreGate::assertOpen(CurrentBuilding::get());
        });
    }

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<HouseRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(HouseRequest::class, 'house_request_id');
    }
}
