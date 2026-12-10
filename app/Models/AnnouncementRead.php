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
 * "This person opened this announcement" — used ONLY to render a count ("Izlasījuši 12"). No screen, export of the
 * house or Filament list ever names a reader. Personal data → written only with gate L-core open (model guard).
 *
 * @property int $id
 * @property int $building_id
 * @property string $announcement_id
 * @property int $user_id
 * @property CarbonImmutable $read_at
 */
class AnnouncementRead extends Model
{
    use BelongsToBuilding;

    public $timestamps = false;

    protected $fillable = ['building_id', 'announcement_id', 'user_id', 'read_at'];

    protected static function booted(): void
    {
        static::creating(static function (): void {
            CoreGate::assertOpen(CurrentBuilding::get());
        });
    }

    protected function casts(): array
    {
        return ['read_at' => 'immutable_datetime', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<Announcement, $this> */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
