<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Enums\PermitStatus;
use App\Enums\PermitType;
use App\Models\Apartment;
use App\Models\Permit;
use App\Models\Vehicle;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;

/**
 * "Pārbaudīt sarakstu" (PARK-023, round 5): the four problems an officer fixes before handing the permit list to the
 * manager — main permits without a car, cars bound to 2+ active permits, expired permits still bound to a car, and
 * apartments with more active main permits than the house allows (settings.parking_limits.main_per_apartment).
 * "Main permits without a car" = the bound car is no longer an ACTIVE vehicle. Permit numbers, apartment numbers and vehicle aliases only — never a plate.
 */
final class PermitListCheck
{
    /**
     * @return array{without_car: list<array{number: string, apartment: string}>, shared_car: list<array{vehicle: string, permits: list<string>, apartment: string}>, expired_bound: list<array{number: string, apartment: string, valid_to: string}>, over_count: list<array{apartment: string, count: int, allowed: int}>}
     */
    public function run(): array
    {
        $today = CarbonImmutable::now('Europe/Riga')->toDateString();
        $allowed = (int) CurrentBuilding::get()->settings->parkingLimits['main_per_apartment'];
        $numbers = Apartment::query()->pluck('number', 'id');
        $apt = static fn ($id): string => (string) ($numbers->get($id) ?? '—');

        $active = Permit::query()->active()->orderBy('number')->get(['id', 'apartment_id', 'number', 'type', 'vehicle_id', 'valid_to']);

        // A main permit always has a vehicle_id while active (DB CHECK), so "without a car" = its car is not an
        // ACTIVE registered vehicle any more (pending, rejected or removed) — "Atrodi caurlaidi" no longer finds it.
        $activeCars = Vehicle::query()->active()->whereIn('id', $active->pluck('vehicle_id')->filter()->unique())->pluck('id')->flip();
        $withoutCar = $active->filter(static fn (Permit $p): bool => $p->type === PermitType::Main && ($p->vehicle_id === null || ! $activeCars->has($p->vehicle_id)))
            ->map(static fn (Permit $p): array => ['number' => (string) $p->number, 'apartment' => $apt($p->apartment_id)])->values()->all();

        $sharedCar = $active->whereNotNull('vehicle_id')->groupBy('vehicle_id')->filter(static fn ($g): bool => $g->count() >= 2)
            ->map(static fn ($g, $vehicleId): array => [
                'vehicle' => (string) __('admin.parking.vehicle.alias', ['ref' => strtoupper(substr((string) $vehicleId, -4))]),
                'permits' => $g->pluck('number')->map(static fn ($n): string => (string) $n)->all(),
                'apartment' => $apt($g->first()->apartment_id),
            ])->values()->all();

        // Expired but still bound: an "active" permit past its end date (parking:maintain has not run yet), or an
        // EXPIRED permit whose car is still an active car of the house with no current permit — the officer either
        // renews the permit or removes the car.
        $boundNow = $active->pluck('vehicle_id')->filter()->flip();
        $expiredStatus = Permit::query()->where('status', PermitStatus::Expired->value)->whereNotNull('vehicle_id')
            ->whereIn('vehicle_id', Vehicle::query()->active()->select('id'))
            ->orderBy('number')->get(['id', 'apartment_id', 'number', 'type', 'vehicle_id', 'valid_to'])
            ->reject(static fn (Permit $p): bool => $boundNow->has($p->vehicle_id))
            ->unique('vehicle_id');
        $expiredBound = $active->filter(static fn (Permit $p): bool => $p->vehicle_id !== null && $p->valid_to !== null && $p->valid_to->toDateString() < $today)
            ->concat($expiredStatus)
            ->map(static fn (Permit $p): array => ['number' => (string) $p->number, 'apartment' => $apt($p->apartment_id), 'valid_to' => $p->valid_to?->format('d.m.Y') ?? ''])
            ->values()->all();

        $overCount = $active->where('type', PermitType::Main)->groupBy('apartment_id')->filter(static fn ($g): bool => $g->count() > $allowed)
            ->map(static fn ($g, $apartmentId): array => ['apartment' => $apt($apartmentId), 'count' => $g->count(), 'allowed' => $allowed])
            ->sortBy('apartment', SORT_NATURAL)->values()->all();

        return ['without_car' => $withoutCar, 'shared_car' => $sharedCar, 'expired_bound' => $expiredBound, 'over_count' => $overCount];
    }
}
