<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Casts\Bytea;
use App\Enums\LookupReason;
use App\Enums\PermitStatus;
use App\Enums\PermitType;
use App\Models\GuestPass;
use App\Models\User;
use App\Models\Vehicle;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;

/**
 * "Atrodi caurlaidi" (PARK-002 → R4 PARK-014, MVP-SPEC C.5): normalize → per-building blind index → `{registered: bool}`.
 * Exact match against ACTIVE vehicles with an active, in-date MAIN permit (pending declarations, cars without a permit
 * and cars whose permit ended answer "Nav caurlaides"). Every lookup is
 * logged in plate_lookups and consumes the shared quota (LookupQuota); the caller authorises first
 * (PlateLookupPolicy: approved member, gate L2, module on).
 */
final class PlateLookupService
{
    public function __construct(
        private readonly PlateVault $vault,
        private readonly LookupQuota $quota,
    ) {}

    public function lookup(User $user, string $typed, LookupReason $reason): LookupResult
    {
        $plate = PlateNormalizer::normalize($typed);
        if ($plate === null) {
            return LookupResult::invalid();
        }

        $building = CurrentBuilding::get();
        $bidx = $this->vault->currentBidx($building, $plate);
        $registered = $this->isRegistered($bidx);
        $guestUntil = ! $registered && $building->settings->parkingFeature('guest_passes') ? $this->guestPassUntil($bidx) : null;

        // The log keeps what the resident was SHOWN: "Ir caurlaide" or "Ir viesa caurlaide" are both a yes.
        $retry = $this->quota->record($user, $bidx, $reason, $registered || $guestUntil !== null);
        if ($retry !== null) {
            return LookupResult::limited($retry);
        }

        return new LookupResult(LookupResult::OK, registered: $registered, guestUntil: $guestUntil);
    }

    /**
     * Round 5 (PARK-022): the end of the plate's active digital guest pass, or null. Never which apartment issued it.
     * Kept apart from isRegistered() on purpose: sightings, owner notices and reveals keep the permit-only meaning.
     */
    public function guestPassUntil(string $bidx): ?CarbonImmutable
    {
        $pass = GuestPass::query()->active()->where('plate_bidx', Bytea::literal($bidx))->orderByDesc('ends_at')->first();

        return $pass?->ends_at;
    }

    /**
     * "Ir caurlaide" (R4, owner 2026-12-09: "parādās vai ir caurlaide vai nav"): an ACTIVE (officer-verified) car that
     * is bound to an ACTIVE, in-date MAIN permit. A car whose permit was returned, revoked or ran out answers "Nav
     * caurlaides" at once (the vehicle itself stays until prune:vehicles); guest permits are never plate-bound (D8).
     */
    public function isRegistered(string $bidx): bool
    {
        $today = CarbonImmutable::now('Europe/Riga')->toDateString();

        return Vehicle::query()->active()->withBidx($bidx)
            ->whereExists(static fn ($q) => $q->from('permits as p')->selectRaw('1')
                ->whereColumn('p.building_id', 'vehicles.building_id')
                ->whereColumn('p.vehicle_id', 'vehicles.id')
                ->where('p.type', PermitType::Main->value)
                ->where('p.status', PermitStatus::Active->value)
                ->where('p.valid_from', '<=', $today)
                ->where(static fn ($w) => $w->whereNull('p.valid_to')->orWhere('p.valid_to', '>=', $today)))
            ->exists();
    }
}
