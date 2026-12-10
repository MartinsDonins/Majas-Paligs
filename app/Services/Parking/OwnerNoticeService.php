<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Casts\Bytea;
use App\Enums\LookupReason;
use App\Enums\ParkingReportCategory;
use App\Enums\PushCategory;
use App\Models\Apartment;
use App\Models\ApartmentMembership;
use App\Models\GuestPass;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Notify\ResidentMessage;
use App\Services\Notify\ResidentNotifier;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Paziņot auto īpašniekam" (round 5, PARK-020 — owner, 2026-12-10: "šodien atkal signalizācija vienam auto skanēja").
 * A resident types a plate and picks a reason; the approved members of the apartment the car belongs to get a
 * ResidentMessage (e-mail + in-app, Web Push through the same Notifier) with the reason, the time and the house —
 * NEVER who reported, the note or the plate.
 *
 * - "Belongs to the house" = PlateLookupService::isRegistered (an ACTIVE car bound to an active, in-date MAIN permit) or,
 *   with guest passes on, an active digital guest pass (then the ISSUING apartment is told). The reporter sees only
 *   "Paziņojums nosūtīts" / "Auto nav reģistrēts šajā mājā" — the same yes / no "Atrodi caurlaidi" gives, so every
 *   attempt consumes one unit of the shared lookup quota and is logged with the shown result (reason owner_notice).
 * - Anti-abuse: per reporter 5 / h and 15 / day (config majas.parking.owner_notice), one notice per car + reason per
 *   30 minutes (a repeat inside it is a "+1" in the queue, nothing is sent), at most 4 notices per car per day across
 *   reasons. Every attempt lands in the parking report queue (ParkingReportService) and is audited (counts / codes).
 */
final class OwnerNoticeService
{
    public function __construct(
        private readonly PlateVault $vault,
        private readonly LookupQuota $quota,
        private readonly PlateLookupService $lookups,
        private readonly ParkingReportService $reports,
        private readonly ResidentNotifier $notifier,
    ) {}

    public function notify(User $reporter, Apartment $reporterApartment, string $typedPlate, ParkingReportCategory $reason, ?string $typedNote = null): ParkingReportResult
    {
        $plate = PlateNormalizer::normalize($typedPlate);
        if ($plate === null || ! in_array($reason, ParkingReportCategory::ownerNotice(), true)) {
            return new ParkingReportResult(ParkingReportResult::INVALID);
        }

        [$note, $noteError] = ShortText::clean($typedNote, 200);
        if ($noteError !== null) {
            return new ParkingReportResult(ParkingReportResult::INVALID_TEXT, textError: $noteError);
        }

        $retry = $this->reporterRetry($reporter);
        if ($retry !== null) {
            return new ParkingReportResult(ParkingReportResult::RATE_LIMITED, retryAfter: $retry);
        }

        $building = CurrentBuilding::get();
        $bidx = $this->vault->currentBidx($building, $plate);
        $targetApartmentId = $this->targetApartment($bidx);
        $registered = $targetApartmentId !== null;

        // The answer is a yes / no about the house's register: logged with the SHOWN result, one shared quota unit.
        $retry = $this->quota->record($reporter, $bidx, LookupReason::OwnerNotice, $registered);
        if ($retry !== null) {
            return new ParkingReportResult(ParkingReportResult::RATE_LIMITED, retryAfter: $retry);
        }

        $recorded = $this->reports->record($reporter, $reporterApartment, $plate, $bidx, $reason, 'owner_notice', $registered, note: $note);
        /** @var ParkingReport $report */
        $report = $recorded['report'];

        $send = $registered && $this->claimNotice($report, $bidx);
        $recipients = $send ? $this->recipients((int) $targetApartmentId) : [];
        $sent = $send ? $this->notifier->notify($recipients, fn (User $u): ResidentMessage => $this->message($u, $reason)) : 0;

        AuditLogger::record('parking_report.owner_notice', $report, data: [
            'category' => $reason->value,
            'sent' => $send,
            'recipients' => $sent,
            'counted' => $recorded['counted'],
        ], actorRole: 'resident');

        if (! $registered) {
            return new ParkingReportResult(ParkingReportResult::NOT_REGISTERED);
        }

        return new ParkingReportResult(ParkingReportResult::SENT, repeat: ! $send);
    }

    /**
     * Recent notices about the cars of this apartment (in-app card on "Manas caurlaides" / Home): category + time only.
     *
     * @return list<array{category: ParkingReportCategory, at: CarbonImmutable}>
     */
    public function recentFor(Apartment $apartment): array
    {
        $since = now()->subHours((int) config('majas.parking.owner_notice.recent_hours', 24));

        $bidxs = Vehicle::query()->active()->where('apartment_id', $apartment->id)->pluck('plate_bidx')
            ->merge(GuestPass::query()->where('apartment_id', $apartment->id)->where('ends_at', '>', $since)->pluck('plate_bidx'))
            // The Bytea cast already decoded the plucked values: decoding the raw bytes again misread a blind index that
            // starts with the bytes "\x" (found by NeighbourToolsNavTest in a sequential run, 0.0.38).
            ->map(static fn ($b): string => (string) $b)
            ->unique()->values();

        if ($bidxs->isEmpty()) {
            return [];
        }

        return ParkingReport::query()
            ->where('owner_notices', '>', 0)
            ->where('last_notified_at', '>', $since)
            ->where(static function ($q) use ($bidxs): void {
                foreach ($bidxs as $bidx) {
                    $q->orWhere('plate_bidx', Bytea::literal($bidx));
                }
            })
            ->orderByDesc('last_notified_at')->limit(5)
            ->get(['id', 'category', 'last_notified_at'])
            ->map(static fn (ParkingReport $r): array => ['category' => $r->category, 'at' => $r->last_notified_at ?? $r->created_at])
            ->values()->all();
    }

    /**
     * The apartment told about this car: the owner of an ACTIVE registered car (the same predicate as "Ir caurlaide"),
     * else — with guest passes on — the apartment that issued an active guest pass for it.
     */
    private function targetApartment(string $bidx): ?int
    {
        if ($this->lookups->isRegistered($bidx)) {
            $apartmentId = Vehicle::query()->active()->withBidx($bidx)->value('apartment_id');

            return $apartmentId !== null ? (int) $apartmentId : null;
        }

        if (CurrentBuilding::get()->settings->parkingFeature('guest_passes')) {
            $apartmentId = GuestPass::query()->active()->where('plate_bidx', Bytea::literal($bidx))->orderByDesc('ends_at')->value('apartment_id');

            return $apartmentId !== null ? (int) $apartmentId : null;
        }

        return null;
    }

    /**
     * Claim the right to send (row-locked): not inside this row's cooldown and under the car's daily cap across reasons.
     */
    private function claimNotice(ParkingReport $report, string $bidx): bool
    {
        $cooldown = max(1, (int) config('majas.parking.owner_notice.cooldown_minutes', 30));
        $plateDay = max(1, (int) config('majas.parking.owner_notice.plate_day', 4));

        return DB::transaction(function () use ($report, $bidx, $cooldown, $plateDay): bool {
            $fresh = ParkingReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();

            if ($fresh->last_notified_at !== null && $fresh->last_notified_at->greaterThan(now()->subMinutes($cooldown))) {
                return false;
            }

            $today = (int) ParkingReport::query()->where('plate_bidx', Bytea::literal($bidx))
                ->where('report_day', $fresh->report_day->toDateString())->sum('owner_notices');
            if ($today >= $plateDay) {
                return false;
            }

            $fresh->forceFill(['owner_notices' => $fresh->owner_notices + 1, 'last_notified_at' => now()])->save();

            return true;
        });
    }

    /**
     * @return list<User>
     */
    private function recipients(int $apartmentId): array
    {
        $ids = ApartmentMembership::query()->approved()->where('apartment_id', $apartmentId)->pluck('user_id');

        return User::query()->whereIn('id', $ids)->whereNull('anonymised_at')->orderBy('id')->get()->all();
    }

    private function message(User $recipient, ParkingReportCategory $reason): ResidentMessage
    {
        $locale = $recipient->preferredLocale();
        $building = CurrentBuilding::get();
        $time = CarbonImmutable::now('Europe/Riga')->format('H:i');
        $params = ['building' => $building->name, 'reason' => $reason->label($locale), 'time' => $time];

        return new ResidentMessage(
            title: __('neighbours.notice.title', $params, $locale),
            body: __('neighbours.notice.body', $params, $locale),
            path: route('building.parking.mine', $building, absolute: false),
            tag: 'parking-notice',
            line: __('neighbours.notice.privacy', [], $locale),
            pushCategory: PushCategory::MyCar,
        );
    }

    /**
     * Seconds until the reporter may send again (owner notices + "+1"s via owner_notice in the last hour / day), or null.
     */
    private function reporterRetry(User $reporter): ?int
    {
        $limits = (array) config('majas.parking.owner_notice');
        $mine = ParkingReportReporter::query()->where('user_id', $reporter->id)->where('via', 'owner_notice');

        foreach ([['user_hour', 3600], ['user_day', 86400]] as [$key, $window]) {
            $rows = (clone $mine)->where('created_at', '>', now()->subSeconds($window));
            if ($rows->count() >= (int) ($limits[$key] ?? PHP_INT_MAX)) {
                $oldest = (clone $rows)->min('created_at');

                return $oldest === null ? 60 : max(1, (int) ceil(now()->diffInSeconds(CarbonImmutable::parse((string) $oldest)->addSeconds($window), false)));
            }
        }

        return null;
    }
}
