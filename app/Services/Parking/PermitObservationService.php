<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Casts\Bytea;
use App\Enums\ObservationSource;
use App\Enums\PermitType;
use App\Models\Permit;
use App\Models\PermitPlateObservation;
use App\Models\User;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Guest-permit observations (PARK-011, ROUND2-SPEC §6.1–6.2, D8): "this car was seen with this guest permit". The
 * plate is sealed with PlateVault (AD table permit_plate_observations, this row's ULID) and indexed with the
 * building's blind index — never stored in plaintext and never bound to the permit. Officer / admin only ("Atzīmēt
 * redzēto auto", audited `permit.observe`), the permit issuer's list import (counted in `import.commit`) or — R4 — an
 * approved resident through GuestPermitReportService (which consumes the shared lookup quota BEFORE calling this;
 * audited `permit.observe` with actor role `self`, deduplicated per permit + plate + day + reporter). Guest permits
 * only (also a DB trigger).
 */
final class PermitObservationService
{
    public function __construct(private readonly PlateVault $vault) {}

    /**
     * @param  User  $officer  the officer / admin, the importing user or (source resident) the reporting resident
     *
     * @throws ParkingActionFailed not_guest | invalid_plate
     */
    public function record(
        User $officer,
        Permit $permit,
        string $typedPlate,
        ?CarbonImmutable $observedOn = null,
        ObservationSource $source = ObservationSource::Officer,
    ): PermitPlateObservation {
        if ($permit->type !== PermitType::Guest) {
            throw new ParkingActionFailed('not_guest');
        }

        $plate = PlateNormalizer::normalize($typedPlate) ?? throw new ParkingActionFailed('invalid_plate');
        $building = CurrentBuilding::get();
        $id = strtolower((string) Str::ulid());
        $sealed = $this->vault->seal($plate, new VaultContext((int) $building->id, 'permit_plate_observations', $id), $building->settings->plateIndexKeyVersion);
        $today = CarbonImmutable::now('Europe/Riga')->startOfDay();

        $observedOn = ($observedOn !== null && $observedOn->lessThanOrEqualTo($today) ? $observedOn : $today)->toDateString();

        // A resident reports a car at most once per permit, plate and day (partial UNIQUE in the database too): a
        // repeated report is answered the same way and stores nothing new, so one neighbour cannot inflate the
        // "bieži ar viesa caurlaidi" day count (R4).
        if ($source === ObservationSource::Resident) {
            $same = PermitPlateObservation::query()
                ->where('permit_id', $permit->id)
                ->where('plate_bidx', Bytea::literal($sealed->bidx))
                ->where('observed_on', $observedOn)
                ->where('created_by', $officer->id)
                ->where('source', ObservationSource::Resident->value)
                ->first();
            if ($same !== null) {
                return $same;
            }
        }

        $observation = PermitPlateObservation::query()->create([
            'id' => $id,
            'permit_id' => $permit->id,
            'plate_ciphertext' => $sealed->ciphertext,
            'plate_bidx' => $sealed->bidx,
            'plate_key_version' => $sealed->keyVersion,
            'observed_on' => $observedOn,
            'source' => $source,
            'created_by' => $officer->id,
        ]);

        match ($source) {
            ObservationSource::Officer => AuditLogger::record('permit.observe', $permit, data: ['permit_number' => $permit->number, 'source' => $source->value]),
            ObservationSource::Resident => AuditLogger::record('permit.observe', $permit, [(int) $officer->id], data: ['permit_number' => $permit->number, 'source' => $source->value], actorRole: 'self'),
            ObservationSource::Import => null, // counted in import.commit
        };

        return $observation;
    }

    /**
     * Decrypt on a policy-gated path only (re-key, reveal).
     */
    public function plateOf(PermitPlateObservation $observation): string
    {
        return $this->vault->open(
            $observation->plate_ciphertext,
            new VaultContext((int) $observation->building_id, 'permit_plate_observations', (string) $observation->id),
            $observation->plate_key_version,
        );
    }
}
