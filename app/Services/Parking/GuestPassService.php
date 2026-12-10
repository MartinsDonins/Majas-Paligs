<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Models\Apartment;
use App\Models\GuestPass;
use App\Models\User;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Digital guest pass (round 5, PARK-022): an owner / tenant / family member issues a pass for ONE plate for 2, 4, 12, 24
 * or 48 hours. House limits per apartment (settings.parking_limits): N passes started per calendar month in Riga
 * (default 10) and at most M active at once (default 2) — checked under a per-apartment advisory lock. The plate is
 * sealed (PlateVault, AD table `guest_passes`) + blind index; the answer never depends on whether the plate is
 * registered anywhere. Ending early is allowed for the apartment and for parking staff. Audited `guest_pass.issue` /
 * `guest_pass.end` (hours / codes only).
 */
final class GuestPassService
{
    public const ISSUED = 'issued';

    public const INVALID = 'invalid';

    public const INVALID_HOURS = 'invalid_hours';

    public const LIMIT_ACTIVE = 'limit_active';

    public const LIMIT_MONTH = 'limit_month';

    public function __construct(private readonly PlateVault $vault) {}

    /**
     * @return array{status: string, pass: ?GuestPass}
     */
    public function issue(User $user, Apartment $apartment, string $typedPlate, int $hours): array
    {
        if (! in_array($hours, GuestPass::HOURS, true)) {
            return ['status' => self::INVALID_HOURS, 'pass' => null];
        }

        $plate = PlateNormalizer::normalize($typedPlate);
        if ($plate === null) {
            return ['status' => self::INVALID, 'pass' => null];
        }

        $building = CurrentBuilding::get();
        $limits = $building->settings->parkingLimits;

        return DB::transaction(function () use ($user, $apartment, $plate, $hours, $building, $limits): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['guest-pass:'.$building->id.':'.$apartment->id]);

            if ($this->activeCount($apartment) >= $limits['guest_pass_active']) {
                return ['status' => self::LIMIT_ACTIVE, 'pass' => null];
            }
            if ($this->usedThisMonth($apartment) >= $limits['guest_pass_month']) {
                return ['status' => self::LIMIT_MONTH, 'pass' => null];
            }

            $id = strtolower((string) Str::ulid());
            $sealed = $this->vault->seal($plate, new VaultContext((int) $building->id, 'guest_passes', $id), $building->settings->plateIndexKeyVersion);
            $now = CarbonImmutable::now();

            $pass = GuestPass::query()->create([
                'id' => $id,
                'apartment_id' => $apartment->id,
                'issued_by' => $user->id,
                'plate_ciphertext' => $sealed->ciphertext,
                'plate_bidx' => $sealed->bidx,
                'plate_key_version' => $sealed->keyVersion,
                'hours' => $hours,
                'starts_at' => $now,
                'ends_at' => $now->addHours($hours),
            ]);

            AuditLogger::record('guest_pass.issue', $pass, data: ['hours' => $hours], actorRole: 'resident');

            return ['status' => self::ISSUED, 'pass' => $pass];
        });
    }

    public function end(User $user, GuestPass $pass, ?string $actorRole = 'resident'): void
    {
        if (! $pass->isActive()) {
            return;
        }

        $pass->forceFill(['ended_at' => now(), 'ended_by' => $user->id])->save();
        AuditLogger::record('guest_pass.end', $pass, data: ['hours' => $pass->hours], actorRole: $actorRole);
    }

    public function activeCount(Apartment $apartment): int
    {
        return GuestPass::query()->active()->where('apartment_id', $apartment->id)->count();
    }

    /**
     * Passes STARTED this calendar month (Europe/Riga) by the apartment — ended-early ones count too.
     */
    public function usedThisMonth(Apartment $apartment): int
    {
        $start = CarbonImmutable::now('Europe/Riga')->startOfMonth()->utc();

        return GuestPass::query()->where('apartment_id', $apartment->id)->where('starts_at', '>=', $start)->count();
    }

    public function plateOf(GuestPass $pass): string
    {
        return $this->vault->open(
            $pass->plate_ciphertext,
            new VaultContext((int) $pass->building_id, 'guest_passes', (string) $pass->id),
            $pass->plate_key_version,
        );
    }
}
