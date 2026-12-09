<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Enums\ObservationSource;
use App\Enums\PermitType;
use App\Enums\VehicleStatus;
use App\Models\Apartment;
use App\Models\Permit;
use App\Models\User;
use App\Models\Vehicle;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Caurlaides — ātrā ievade" (R4, owner request 2026-12-09): parking_officer / building_admin type one paper permit
 * after another — number, type, apartment, 1–3 plates, valid until — and Enter saves. Mirrors the permit issuer's
 * list import (PermitImportHandler, ROUND2-SPEC §6.3) through the existing services, in ONE transaction per permit:
 *
 * - main permit: the first plate is found (active vehicle of THIS apartment, reused) or created active
 *   (VehicleRegistry::officerCreate, sealed + blind index) and bound; further plates become active vehicles of the
 *   apartment (not bound — a main permit carries one car). A plate active in ANOTHER apartment refuses the save
 *   (`conflict`, nothing stored).
 * - guest permit: never plate-bound (D8) — every plate becomes an officer observation (PermitObservationService).
 *
 * check() gives the warnings before saving (codes only, never a plate or another apartment's number): same number
 * already active (here / elsewhere / other type), plate already registered here / in another apartment. Callers
 * authorise (PermitPolicy::create) — model guards enforce gate L1.
 */
final class PermitQuickEntryService
{
    public const MAX_PLATES = 3;

    public function __construct(
        private readonly PermitService $permits,
        private readonly VehicleRegistry $vehicles,
        private readonly PermitObservationService $observations,
        private readonly PlateVault $vault,
    ) {}

    /**
     * Warnings for the form (codes → translated by the page). `errors` block the save, `notes` are information.
     *
     * @param  list<string>  $plates
     * @return array{errors: list<string>, notes: list<string>}
     */
    public function check(?Apartment $apartment, string $number, PermitType $type, array $plates): array
    {
        $errors = [];
        $notes = [];

        $canonical = null;
        if (trim($number) !== '') {
            try {
                $canonical = PermitService::canonicalNumber($number);
            } catch (ParkingActionFailed) {
                $errors[] = 'invalid_number';
            }
        }

        if ($canonical !== null) {
            $same = Permit::query()->active()->where('number', $canonical)->get(['id', 'apartment_id', 'type']);
            foreach ($same as $p) {
                if ($p->type !== $type) {
                    $notes[] = 'number_other_type';
                } elseif ($apartment !== null && (int) $p->apartment_id === (int) $apartment->id) {
                    $errors[] = 'number_here';
                } else {
                    $errors[] = 'number_elsewhere';
                }
            }
        }

        $building = CurrentBuilding::get();
        $seen = [];
        foreach ($this->normalized($plates) as $i => $plate) {
            if ($plate === null) {
                $errors[] = 'invalid_plate';

                continue;
            }
            if (isset($seen[$plate])) {
                $errors[] = 'plate_twice';

                continue;
            }
            $seen[$plate] = true;

            $bidx = $this->vault->currentBidx($building, $plate);
            $active = Vehicle::query()->active()->withBidx($bidx)->first(['id', 'apartment_id']);
            if ($active !== null && ($apartment === null || (int) $active->apartment_id !== (int) $apartment->id)) {
                // A guest permit only records an observation: another apartment's car is information, not an error.
                if ($type === PermitType::Main) {
                    $errors[] = 'plate_elsewhere';
                } else {
                    $notes[] = 'plate_elsewhere_guest';
                }
            } elseif ($active !== null) {
                $notes[] = 'plate_here';
            }
            if ($type === PermitType::Main && $i === 0 && $active !== null && $apartment !== null
                && (int) $active->apartment_id === (int) $apartment->id
                && Permit::query()->active()->where('type', PermitType::Main->value)->where('vehicle_id', $active->id)->exists()) {
                $notes[] = 'plate_has_main';
            }
        }

        return ['errors' => array_values(array_unique($errors)), 'notes' => array_values(array_unique($notes))];
    }

    /**
     * Save one permit with its plates (one transaction).
     *
     * @param  list<string>  $plates  1–3 typed plates (empty strings ignored); the first is bound to a main permit
     * @return array{permit: Permit, vehicles_created: int, vehicles_reused: int, observations: int}
     *
     * @throws ParkingActionFailed invalid_number | invalid_plate | vehicle_required | conflict | overlap | invalid_period
     */
    public function save(
        User $officer,
        Apartment $apartment,
        string $number,
        PermitType $type,
        array $plates,
        ?CarbonImmutable $validTo,
        ?CarbonImmutable $validFrom = null,
    ): array {
        $typed = array_values(array_filter(array_map('trim', $plates), static fn (string $p): bool => $p !== ''));
        if (count($typed) > self::MAX_PLATES) {
            $typed = array_slice($typed, 0, self::MAX_PLATES);
        }
        $normalized = $this->normalized($typed);
        if (in_array(null, $normalized, true)) {
            throw new ParkingActionFailed('invalid_plate');
        }
        /** @var list<string> $normalized */
        $normalized = array_values(array_unique($normalized));
        if ($type === PermitType::Main && $normalized === []) {
            throw new ParkingActionFailed('vehicle_required');
        }

        $from = $validFrom ?? CarbonImmutable::now('Europe/Riga')->startOfDay();

        return DB::transaction(function () use ($officer, $apartment, $number, $type, $normalized, $validTo, $from): array {
            $created = 0;
            $reused = 0;
            $observations = 0;
            $bound = null;

            if ($type === PermitType::Main) {
                foreach ($normalized as $plate) {
                    [$vehicle, $isNew] = $this->findOrCreateVehicle($officer, $apartment, $plate);
                    $isNew ? $created++ : $reused++;
                    $bound ??= $vehicle;
                }
            }

            $permit = $this->permits->issue($officer, $apartment, $number, $type, $bound, $from, $validTo);

            if ($type === PermitType::Guest) {
                foreach ($normalized as $plate) {
                    $this->observations->record($officer, $permit, $plate, null, ObservationSource::Officer);
                    $observations++;
                }
            }

            return ['permit' => $permit, 'vehicles_created' => $created, 'vehicles_reused' => $reused, 'observations' => $observations];
        });
    }

    /**
     * "Pievienot auto" on the permit list: an active vehicle for the permit's apartment (reused when the plate is
     * already registered there). Optionally bound to the (main) permit via a plate change that keeps the history.
     *
     * @return array{vehicle: Vehicle, created: bool, permit: Permit}
     *
     * @throws ParkingActionFailed invalid_plate | conflict | vehicle_mismatch | overlap
     */
    public function addVehicle(User $officer, Permit $permit, string $typedPlate, bool $bind = false): array
    {
        $plate = PlateNormalizer::normalize($typedPlate) ?? throw new ParkingActionFailed('invalid_plate');
        $apartment = Apartment::query()->findOrFail($permit->apartment_id);

        return DB::transaction(function () use ($officer, $permit, $plate, $apartment, $bind): array {
            [$vehicle, $isNew] = $this->findOrCreateVehicle($officer, $apartment, $plate);

            if ($bind && $permit->type === PermitType::Main && (string) $permit->vehicle_id !== (string) $vehicle->id) {
                $permit = $this->permits->replace($officer, $permit, $vehicle);
            }

            return ['vehicle' => $vehicle, 'created' => $isNew, 'permit' => $permit];
        });
    }

    /**
     * @return array{0: Vehicle, 1: bool} the vehicle and whether it was created now
     *
     * @throws ParkingActionFailed conflict
     */
    private function findOrCreateVehicle(User $officer, Apartment $apartment, string $plate): array
    {
        $bidx = $this->vault->currentBidx(CurrentBuilding::get(), $plate);
        $existing = Vehicle::query()->active()->withBidx($bidx)->first();

        if ($existing !== null) {
            if ((int) $existing->apartment_id !== (int) $apartment->id) {
                throw new ParkingActionFailed('conflict');
            }

            return [$existing, false];
        }

        // A pending declaration of the same plate in this apartment is confirmed instead of duplicated.
        $pending = Vehicle::query()->where('status', VehicleStatus::Pending->value)->withBidx($bidx)
            ->where('apartment_id', $apartment->id)->first();
        if ($pending !== null) {
            return [$this->vehicles->activate($officer, $pending), false];
        }

        return [$this->vehicles->officerCreate($officer, $apartment, $plate), true];
    }

    /**
     * @param  list<string>  $plates
     * @return list<string|null>
     */
    private function normalized(array $plates): array
    {
        return array_map(static fn (string $p): ?string => PlateNormalizer::normalize($p), array_values(array_filter(array_map('trim', $plates), static fn (string $p): bool => $p !== '')));
    }
}
