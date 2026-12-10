<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\Bytea;
use App\Enums\ParkingReportCategory;
use App\Enums\ParkingReportStatus;
use App\Gdpr\GuardedByParkingGate;
use App\Tenancy\BelongsToBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One car + one category + one day in the house's parking report queue (round 5, PARK-020 / PARK-021): the owner
 * notices ("Paziņot auto īpašniekam") and the residents' problem reports. A repeat the same day is a "+1"
 * (`reports_count`, one ParkingReportReporter row per person). Visible to parking_officer / building_admin only; the
 * reporters through an audited action, `note` / `place` / `registered` never reach the car's apartment or a reporter.
 * Plate as PlateVault ciphertext (AD table `parking_reports`) + blind index; photo 90 days, record 12 months.
 *
 * @property string $id
 * @property int $building_id
 * @property string $plate_ciphertext
 * @property string $plate_bidx
 * @property int $plate_key_version
 * @property ParkingReportCategory $category
 * @property CarbonImmutable $report_day
 * @property string|null $place
 * @property string|null $note
 * @property ParkingReportStatus $status
 * @property int $reports_count
 * @property int $owner_notices
 * @property CarbonImmutable|null $last_notified_at
 * @property bool $registered
 * @property int|null $reporter_user_id
 * @property string|null $photo_path
 * @property int|null $photo_bytes
 * @property int|null $photo_user_id
 * @property CarbonImmutable|null $photo_deleted_at
 * @property int|null $handled_by
 * @property CarbonImmutable|null $handled_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ParkingReport extends Model
{
    use BelongsToBuilding;
    use GuardedByParkingGate;
    use HasUlids;

    protected $fillable = [
        'id', 'building_id', 'plate_ciphertext', 'plate_bidx', 'plate_key_version', 'category', 'report_day', 'place', 'note',
        'status', 'reports_count', 'owner_notices', 'last_notified_at', 'registered', 'reporter_user_id', 'photo_path',
        'photo_bytes', 'photo_user_id', 'photo_deleted_at', 'handled_by', 'handled_at',
    ];

    protected $hidden = ['plate_ciphertext', 'plate_bidx', 'registered', 'photo_path', 'note', 'reporter_user_id', 'photo_user_id'];

    protected $attributes = ['status' => 'new', 'reports_count' => 1, 'owner_notices' => 0, 'registered' => false];

    protected function casts(): array
    {
        return [
            'plate_ciphertext' => Bytea::class,
            'plate_bidx' => Bytea::class,
            'plate_key_version' => 'integer',
            'category' => ParkingReportCategory::class,
            'report_day' => 'immutable_date',
            'status' => ParkingReportStatus::class,
            'reports_count' => 'integer',
            'owner_notices' => 'integer',
            'last_notified_at' => 'immutable_datetime',
            'registered' => 'boolean',
            'photo_bytes' => 'integer',
            'photo_deleted_at' => 'immutable_datetime',
            'handled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<ParkingReportReporter, $this> */
    public function reporters(): HasMany
    {
        return $this->hasMany(ParkingReportReporter::class, 'report_id');
    }

    public function hasPhoto(): bool
    {
        return $this->photo_path !== null && $this->photo_deleted_at === null;
    }

    /**
     * What a REPORTER sees: "submitted" while new, "handled" afterwards — never the officer's working state.
     */
    public function reporterState(): string
    {
        return $this->status === ParkingReportStatus::New ? 'submitted' : 'handled';
    }

    /**
     * Short queue reference ("Z-3F9A") from a hash of the blind index: the same car shares it, it says nothing about the
     * plate.
     */
    public function groupRef(): string
    {
        return 'Z-'.strtoupper(substr(hash('sha256', 'report-group:'.$this->building_id.':'.bin2hex((string) $this->plate_bidx)), 0, 4));
    }
}
