<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Casts\Bytea;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * "Viesu caurlaižu analītika" (R4, owner request 2026-12-09: "piefiksējam cik bieži ar viesa atļauju stāv kāda konkrēta
 * mašīna — varbūt visu laiku izmanto viesu atļauju"). Pure SQL over permit_plate_observations (officer, import and
 * resident reports) grouped by the plate's blind index — never a decryption:
 *
 * - byPlate(): per car — distinct days seen with ANY guest permit in the last 30 and 90 days, distinct guest permits,
 *   reporting sources, last seen, whether the car is an ACTIVE registered car of the house (blind index match), and the
 *   flag "bieži ar viesa caurlaidi" (days in 30 ≥ config majas.parking.guest_frequent.min_days_30). Sorted by days.
 * - byPermit(): per guest permit — distinct cars (as refs) and days in the window.
 *
 * Round 5 (PARK-022): digital guest passes count too — every Riga day a pass covered is a "seen with a guest permission"
 * day with the source label `pass` (`pass_days`), next to the paper permit observations (`import` / `officer` /
 * `resident`). Passes have no permit, so they never appear in byPermit().
 *
 * Rows carry a REF derived from a hash of (building, blind index) — stable per house, says nothing about the plate.
 * The plate itself is only ever shown through RevealService::revealObservedPlate (reason, cap 10/day, audit, notice).
 * Callers authorise (Gate parking-analytics = parking_officer / building_admin at gate L1).
 */
final class GuestPermitAnalytics
{
    public const WINDOWS = [30, 90];

    /**
     * @return list<array{ref: string, days_30: int, days_90: int, permits: int, observations: int, residents: int, pass_days: int, last_seen: string, registered: bool, frequent: bool}>
     */
    public function byPlate(int $limit = 200): array
    {
        $b = CurrentBuilding::id();
        $today = CarbonImmutable::now('Europe/Riga')->startOfDay();
        $threshold = self::frequentDays();

        $since90 = $today->subDays(90)->toDateString();
        $rows = DB::select(<<<'SQL'
            WITH seen AS (
                SELECT o.plate_bidx, o.observed_on AS d, o.permit_id, o.source, o.created_by
                  FROM permit_plate_observations o
                 WHERE o.building_id = ? AND o.observed_on > ?::date
                UNION ALL
                SELECT g.plate_bidx, gs.d::date, NULL::bigint, 'pass', g.issued_by
                  FROM guest_passes g
                 CROSS JOIN LATERAL generate_series(
                       (g.starts_at AT TIME ZONE 'Europe/Riga')::date,
                       (LEAST(coalesce(g.ended_at, g.ends_at), g.ends_at) AT TIME ZONE 'Europe/Riga')::date,
                       interval '1 day') AS gs(d)
                 WHERE g.building_id = ? AND gs.d::date > ?::date AND gs.d::date <= ?::date
            )
            SELECT s.plate_bidx,
                   count(DISTINCT s.d) FILTER (WHERE s.d > ?::date) AS days_30,
                   count(DISTINCT s.d) AS days_90,
                   count(DISTINCT s.permit_id) AS permits,
                   count(*) FILTER (WHERE s.source <> 'pass') AS observations,
                   count(DISTINCT s.created_by) FILTER (WHERE s.source = 'resident') AS residents,
                   count(DISTINCT s.d) FILTER (WHERE s.source = 'pass') AS pass_days,
                   max(s.d) AS last_seen,
                   EXISTS (SELECT 1 FROM vehicles v WHERE v.building_id = ? AND v.plate_bidx = s.plate_bidx AND v.status = 'active') AS registered
              FROM seen s
             GROUP BY s.plate_bidx
             ORDER BY days_30 DESC, days_90 DESC, last_seen DESC
             LIMIT ?
            SQL, [$b, $since90, $b, $since90, $today->toDateString(), $today->subDays(30)->toDateString(), $b, max(1, $limit)]);

        return array_map(static fn (object $r): array => [
            'ref' => self::ref((int) $b, (string) Bytea::decode($r->plate_bidx)),
            'days_30' => (int) $r->days_30,
            'days_90' => (int) $r->days_90,
            'permits' => (int) $r->permits,
            'observations' => (int) $r->observations,
            'residents' => (int) $r->residents,
            'pass_days' => (int) $r->pass_days,
            'last_seen' => (string) $r->last_seen,
            'registered' => (bool) $r->registered,
            'frequent' => (int) $r->days_30 >= $threshold,
        ], $rows);
    }

    /**
     * @return list<array{permit_id: int, number: string, status: string, cars: list<string>, days: int, last_seen: string}>
     */
    public function byPermit(int $days = 90, int $limit = 200): array
    {
        $b = CurrentBuilding::id();
        $since = CarbonImmutable::now('Europe/Riga')->startOfDay()->subDays(max(1, $days))->toDateString();

        $rows = DB::select(<<<'SQL'
            SELECT p.id, p.number, p.status,
                   string_agg(DISTINCT encode(o.plate_bidx, 'hex'), ',') AS cars,
                   count(DISTINCT o.observed_on) AS days,
                   max(o.observed_on) AS last_seen
              FROM permit_plate_observations o
              JOIN permits p ON p.building_id = o.building_id AND p.id = o.permit_id
             WHERE o.building_id = ? AND o.observed_on > ?::date
             GROUP BY p.id, p.number, p.status
             ORDER BY count(DISTINCT o.observed_on) DESC, p.number
             LIMIT ?
            SQL, [$b, $since, max(1, $limit)]);

        return array_map(static fn (object $r): array => [
            'permit_id' => (int) $r->id,
            'number' => (string) $r->number,
            'status' => (string) $r->status,
            'cars' => array_values(array_map(static fn (string $hex): string => self::ref((int) $b, (string) hex2bin($hex)), array_filter(explode(',', (string) $r->cars)))),
            'days' => (int) $r->days,
            'last_seen' => (string) $r->last_seen,
        ], $rows);
    }

    /**
     * The blind index behind a ref (only among cars observed in the last 90 days), or null.
     */
    public function bidxForRef(string $ref): ?string
    {
        $b = CurrentBuilding::id();
        $since = CarbonImmutable::now('Europe/Riga')->startOfDay()->subDays(90)->toDateString();

        $bidxs = DB::table('permit_plate_observations')->where('building_id', $b)->where('observed_on', '>', $since)
            ->distinct()->pluck('plate_bidx')
            ->merge(DB::table('guest_passes')->where('building_id', $b)->where('ends_at', '>', $since)->distinct()->pluck('plate_bidx'));

        foreach ($bidxs as $raw) {
            $bidx = (string) Bytea::decode($raw);
            if (hash_equals(self::ref((int) $b, $bidx), $ref)) {
                return $bidx;
            }
        }

        return null;
    }

    /**
     * Stable per-house label of a car ("G-3F9A2C") from a hash of the blind index — not reversible to a plate.
     */
    public static function ref(int $buildingId, string $bidx): string
    {
        return 'G-'.strtoupper(substr(hash('sha256', 'guest-car:'.$buildingId.':'.bin2hex($bidx)), 0, 6));
    }

    public static function frequentDays(): int
    {
        return max(1, (int) config('majas.parking.guest_frequent.min_days_30', 8));
    }
}
