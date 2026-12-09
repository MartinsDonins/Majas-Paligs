<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Enums\LookupReason;
use App\Enums\ObservationSource;
use App\Enums\PermitType;
use App\Models\Permit;
use App\Models\User;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Atrodi caurlaidi" → tab "Viesa caurlaide" (R4, owner request 2026-12-09): an approved resident types the number on
 * a guest permit behind a windscreen and the car's plate. The house learns how often one car parks with a guest
 * permit ("varbūt visu laiku izmanto viesu atļauju"); guest permits stay NOT plate-bound (D8).
 *
 * - The caller authorises first (PermitPolicy::reportGuest: approved member, gate L2, module on).
 * - Every attempt with a valid plate and number consumes one unit of the shared lookup quota and writes one
 *   plate_lookups row (reason `guest_report`, result NULL) — found or not, so the quota also caps guessing permit
 *   numbers. Rate-limited attempts store nothing.
 * - Found = an ACTIVE, currently valid GUEST permit with exactly that number. Then a sealed observation (source
 *   `resident`, deduplicated per permit + plate + day + reporter) is stored and audited `permit.observe`.
 * - Not found (unknown number, a main permit, expired, returned …) → audited `permit.guest_report`, nothing else.
 * - The answer is only "Paldies, atzīmēts" + whether that guest permit number is in the register. It never depends on
 *   the plate (no registration oracle) and never names an apartment.
 */
final class GuestPermitReportService
{
    public function __construct(
        private readonly PlateVault $vault,
        private readonly LookupQuota $quota,
        private readonly PermitObservationService $observations,
    ) {}

    public function report(User $resident, string $typedNumber, string $typedPlate): GuestReportResult
    {
        $plate = PlateNormalizer::normalize($typedPlate);
        if ($plate === null) {
            return new GuestReportResult(GuestReportResult::INVALID_PLATE);
        }

        try {
            $number = PermitService::canonicalNumber($typedNumber);
        } catch (ParkingActionFailed) {
            return new GuestReportResult(GuestReportResult::INVALID_NUMBER);
        }

        $retry = $this->quota->record($resident, $this->vault->currentBidx(CurrentBuilding::get(), $plate), LookupReason::GuestReport, null);
        if ($retry !== null) {
            return new GuestReportResult(GuestReportResult::RATE_LIMITED, retryAfter: max(1, $retry));
        }

        $permit = $this->findGuestPermit($number);

        if ($permit === null) {
            AuditLogger::record('permit.guest_report', ['permit', 'none'], [(int) $resident->id], data: ['found' => false], actorRole: 'self');

            return new GuestReportResult(GuestReportResult::OK, permitFound: false);
        }

        DB::transaction(fn () => $this->observations->record($resident, $permit, $plate, null, ObservationSource::Resident));

        return new GuestReportResult(GuestReportResult::OK, permitFound: true);
    }

    /**
     * The active, currently valid guest permit with exactly this canonical number (the overlap constraint allows at
     * most one active permit per number and type in a house).
     */
    private function findGuestPermit(string $number): ?Permit
    {
        $today = CarbonImmutable::now('Europe/Riga')->toDateString();

        return Permit::query()->active()
            ->where('type', PermitType::Guest->value)
            ->where('number', $number)
            ->where('valid_from', '<=', $today)
            ->where(static fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->first();
    }
}
