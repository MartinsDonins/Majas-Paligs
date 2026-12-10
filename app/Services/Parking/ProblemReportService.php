<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Casts\Bytea;
use App\Enums\BuildingRoleType;
use App\Enums\LookupReason;
use App\Enums\ParkingReportCategory;
use App\Models\Apartment;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Models\User;
use App\Notifications\Alerts;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;

/**
 * "Ziņot par problēmu" (round 5, PARK-021): a resident reports a car — plate, category (nav caurlaides / aizšķērso /
 * invalīdu vieta / signalizācija / cits), an optional short place text and an optional photo (re-encoded in the browser
 * AND here, EXIF / GPS stripped, SightingPhotoProcessor). The answer is ALWAYS the same neutral "Paldies, ziņojums nodots"
 * — never whether the car is registered — so a report is not a lookup; it still consumes one unit of the shared quota
 * (reason problem_report, result NULL). The same car + category the same day merges into one queue row ("+1").
 *
 * Limits (config majas.parking.reports): 10 per reporter per day, 3 per reporter per car per day, 150 per house per day;
 * photos 50 per house per day and 500 MB stored — over those the report is kept without its photo. The house's officer
 * and admins get count-only alerts at 50 % / 100 % of the house cap.
 */
final class ProblemReportService
{
    public function __construct(
        private readonly PlateVault $vault,
        private readonly LookupQuota $quota,
        private readonly PlateLookupService $lookups,
        private readonly ParkingReportService $reports,
        private readonly SightingPhotoProcessor $photos,
        private readonly Alerts $alerts,
    ) {}

    public function submit(User $reporter, Apartment $apartment, string $typedPlate, ParkingReportCategory $category, ?string $typedPlace = null, ?string $photoPath = null): ParkingReportResult
    {
        $plate = PlateNormalizer::normalize($typedPlate);
        if ($plate === null || ! in_array($category, ParkingReportCategory::problem(), true)) {
            return new ParkingReportResult(ParkingReportResult::INVALID);
        }

        [$place, $placeError] = ShortText::clean($typedPlace, 120);
        if ($placeError !== null) {
            return new ParkingReportResult(ParkingReportResult::INVALID_TEXT, textError: $placeError);
        }

        $building = CurrentBuilding::get();
        $limits = (array) config('majas.parking.reports');
        $bidx = $this->vault->currentBidx($building, $plate);
        $dayAgo = now()->subDay();
        $today = CarbonImmutable::now('Europe/Riga')->toDateString();

        $mine = ParkingReportReporter::query()->where('user_id', $reporter->id)->where('via', 'report')->where('created_at', '>', $dayAgo);
        $mineThisCar = ParkingReportReporter::query()->where('user_id', $reporter->id)->where('via', 'report')
            ->whereIn('report_id', ParkingReport::query()->select('id')->where('plate_bidx', Bytea::literal($bidx))->where('report_day', $today));
        $houseToday = ParkingReportReporter::query()->where('via', 'report')->where('created_at', '>', $dayAgo)->count();

        if ($mine->count() >= (int) $limits['user_day'] || $mineThisCar->count() >= (int) $limits['user_plate_day'] || $houseToday >= (int) $limits['building_day']) {
            return new ParkingReportResult(ParkingReportResult::LIMIT);
        }

        $jpeg = null;
        $photoDropped = false;
        if ($photoPath !== null) {
            $photosToday = ParkingReport::query()->where('created_at', '>', $dayAgo)->whereNotNull('photo_path')->count();
            $stored = (int) ParkingReport::query()->whereNotNull('photo_path')->whereNull('photo_deleted_at')->sum('photo_bytes');

            if ($photosToday >= (int) $limits['building_photos_day'] || $stored >= (int) $limits['building_photo_mb'] * 1024 * 1024) {
                $photoDropped = true;
            } else {
                try {
                    $jpeg = $this->photos->process($photoPath);
                } catch (PhotoRejected $e) {
                    return new ParkingReportResult(ParkingReportResult::PHOTO_REJECTED, photoReason: $e->reason);
                }
            }
        }

        // A report is never a lookup: the log stores NULL and the answer below never depends on the register.
        $retry = $this->quota->record($reporter, $bidx, LookupReason::ProblemReport, null);
        if ($retry !== null) {
            return new ParkingReportResult(ParkingReportResult::RATE_LIMITED, retryAfter: $retry);
        }

        $recorded = $this->reports->record($reporter, $apartment, $plate, $bidx, $category, 'report', $this->lookups->isRegistered($bidx), place: $place);
        /** @var ParkingReport $report */
        $report = $recorded['report'];

        $photoStored = false;
        if ($jpeg !== null && ! $report->hasPhoto()) {
            $path = "building/{$building->id}/parking-reports/{$report->id}.jpg";
            ParkingReportService::disk()->put($path, $jpeg);
            $report->forceFill(['photo_path' => $path, 'photo_bytes' => strlen($jpeg), 'photo_user_id' => $reporter->id, 'photo_deleted_at' => null])->save();
            $photoStored = true;
        }

        AuditLogger::record('parking_report.create', $report, data: [
            'category' => $category->value,
            'merged' => ! $recorded['created'],
            'counted' => $recorded['counted'],
            'photo' => $photoStored,
        ], actorRole: 'resident');

        $this->alertOnQuota($houseToday + 1, (int) $limits['building_day']);

        return new ParkingReportResult(ParkingReportResult::SUBMITTED, photoDropped: $photoDropped);
    }

    private function alertOnQuota(int $count, int $limit): void
    {
        if ($limit > 0 && ($count === (int) ceil($limit / 2) || $count === $limit)) {
            $this->alerts->building(CurrentBuilding::get(), 'parking-report-building', 'day', $count, $limit, [
                BuildingRoleType::ParkingOfficer->value, BuildingRoleType::BuildingAdmin->value,
            ]);
        }
    }
}
