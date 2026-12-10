<?php

declare(strict_types=1);

namespace App\Models;

use App\Gdpr\GuardedByParkingGate;
use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's "+1" on a parking report (round 5): who reported is visible to parking_officer / building_admin only,
 * through the audited "Ziņotāji" action. Also the counter for the per-reporter limits. Erasure deletes the person's
 * rows (the report's count stays as house data).
 *
 * @property int $id
 * @property int $building_id
 * @property string $report_id
 * @property int|null $user_id
 * @property int $apartment_id
 * @property string $via report | owner_notice
 * @property CarbonImmutable $created_at
 * @property-read ParkingReport $report
 */
class ParkingReportReporter extends Model
{
    use BelongsToBuilding;
    use GuardedByParkingGate;

    public const UPDATED_AT = null;

    protected $fillable = ['building_id', 'report_id', 'user_id', 'apartment_id', 'via'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<ParkingReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(ParkingReport::class, 'report_id');
    }
}
