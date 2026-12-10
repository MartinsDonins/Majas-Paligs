<?php

declare(strict_types=1);

namespace App\Services\House;

use App\Audit\AuditLogger;
use App\Models\Apartment;
use App\Models\User;
use App\Models\WaterLossMonth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Water losses (WATER-001 "Ūdens zudumi"): the building_admin copies the house totals from the manager's monthly bill
 * (house meter, sum of the apartment meters, the loss charge for the house, billed apartments); residents see the
 * trend and averages — never an apartment's own data (none is stored). The meter-decision helper compares the
 * neutral options with a simple payback estimate that uses only these house averages and the user's own inputs.
 */
final class WaterLossService
{
    /**
     * Create or correct one month (building_admin). Returns the saved row.
     *
     * @param  array{period: string, house_m3: mixed, apartments_m3: mixed, loss_eur: mixed, apartments_count?: mixed, note?: ?string}  $input
     */
    public function save(User $user, array $input, ?WaterLossMonth $month = null): WaterLossMonth
    {
        Gate::forUser($user)->authorize($month === null ? 'create' : 'update', $month ?? WaterLossMonth::class);

        $period = self::period((string) ($input['period'] ?? ''));
        $values = [
            'period' => $period->toDateString(),
            'house_m3' => self::number($input['house_m3'] ?? null, 'house_m3'),
            'apartments_m3' => self::number($input['apartments_m3'] ?? null, 'apartments_m3'),
            'loss_eur' => self::number($input['loss_eur'] ?? null, 'loss_eur'),
            'apartments_count' => filled($input['apartments_count'] ?? null) ? (int) $input['apartments_count'] : self::defaultApartments(),
            'note' => filled($input['note'] ?? null) ? mb_substr(trim((string) $input['note']), 0, 300) : null,
        ];
        if ($values['apartments_count'] < 1 || $values['apartments_count'] > 5000) {
            throw ValidationException::withMessages(['apartments_count' => __('house.water.invalid_number')]);
        }

        $duplicate = WaterLossMonth::query()->where('period', $values['period'])
            ->when($month !== null, fn ($q) => $q->whereKeyNot($month->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['period' => __('house.water.duplicate_month')]);
        }

        $month ??= new WaterLossMonth(['created_by_user_id' => $user->id]);
        $month->fill($values)->save();
        $month->refresh();

        AuditLogger::record($month->wasRecentlyCreated ? 'water_loss.create' : 'water_loss.update', $month, data: ['period' => $values['period']]);

        return $month;
    }

    public function delete(User $user, WaterLossMonth $month): void
    {
        Gate::forUser($user)->authorize('delete', $month);
        AuditLogger::record('water_loss.delete', $month, data: ['period' => $month->period->toDateString()]);
        $month->delete();
    }

    /**
     * The last $months months that have data, oldest first.
     *
     * @return Collection<int, WaterLossMonth>
     */
    public function series(int $months = 24): Collection
    {
        return WaterLossMonth::query()->orderByDesc('period')->limit($months)->get()->sortBy('period')->values();
    }

    /**
     * Averages over the last 12 months with data (residents' summary + the decision helper).
     *
     * @return array{months: int, avg_per_apartment: float, total_eur: float, avg_percent: ?float, avg_loss_m3: float, latest: ?WaterLossMonth}
     */
    public function summary(): array
    {
        $rows = $this->series(12);
        $count = $rows->count();
        $percents = $rows->map(static fn (WaterLossMonth $m): ?float => $m->lossPercent())->filter(static fn (?float $p): bool => $p !== null);

        return [
            'months' => $count,
            'avg_per_apartment' => $count > 0 ? round($rows->avg(static fn (WaterLossMonth $m): float => $m->perApartmentEur()), 2) : 0.0,
            'total_eur' => round((float) $rows->sum(static fn (WaterLossMonth $m): float => (float) $m->loss_eur), 2),
            'avg_percent' => $percents->isNotEmpty() ? round((float) $percents->avg(), 1) : null,
            'avg_loss_m3' => $count > 0 ? round((float) $rows->avg(static fn (WaterLossMonth $m): float => (float) $m->loss_m3), 1) : 0.0,
            'latest' => $rows->last(),
        ];
    }

    /**
     * Bars for the server-rendered SVG chart: per-apartment EUR, loss %, label, bar height 0–100.
     *
     * @param  Collection<int, WaterLossMonth>  $rows
     * @return list<array{label: string, iso: string, eur: float, percent: ?float, height: float}>
     */
    public static function chartBars(Collection $rows): array
    {
        $max = max(0.01, (float) $rows->max(static fn (WaterLossMonth $m): float => $m->perApartmentEur()));

        return $rows->map(static fn (WaterLossMonth $m): array => [
            'label' => $m->period->format('m.y'),
            'iso' => $m->period->format('Y-m'),
            'eur' => $m->perApartmentEur(),
            'percent' => $m->lossPercent(),
            'height' => round($m->perApartmentEur() / $max * 100, 1),
        ])->values()->all();
    }

    /**
     * Payback estimate of remote-read apartment meters, from house averages and the user's inputs only.
     * Saving per apartment per month = average loss charge × expected reduction; payback = (meter cost) ÷
     * (saving − monthly service fee). Null when the saving does not cover the fee (never pays back).
     *
     * @return array{saving_month: float, net_month: float, months: ?int}
     */
    public static function payback(float $avgLossPerApartment, float $meterCost, float $yearlyFee, int $reductionPercent): array
    {
        $reduction = max(0, min(100, $reductionPercent)) / 100;
        $saving = round($avgLossPerApartment * $reduction, 2);
        $net = round($saving - max(0.0, $yearlyFee) / 12, 2);

        return [
            'saving_month' => $saving,
            'net_month' => $net,
            'months' => $net > 0 && $meterCost >= 0 ? (int) ceil(max(0.0, $meterCost) / $net) : null,
        ];
    }

    public static function defaultApartments(): int
    {
        return max(1, Apartment::query()->active()->count());
    }

    private static function period(string $value): CarbonImmutable
    {
        try {
            $period = preg_match('/^\d{4}-\d{2}$/', $value) === 1
                ? CarbonImmutable::createFromFormat('!Y-m', $value, 'Europe/Riga')
                : CarbonImmutable::parse($value, 'Europe/Riga');
        } catch (\Throwable) {
            throw ValidationException::withMessages(['period' => __('house.water.invalid_month')]);
        }
        if (! $period instanceof CarbonImmutable) {
            throw ValidationException::withMessages(['period' => __('house.water.invalid_month')]);
        }
        $period = $period->startOfMonth();
        if ($period->isAfter(now('Europe/Riga')->startOfMonth()) || $period->year < 2015) {
            throw ValidationException::withMessages(['period' => __('house.water.invalid_month')]);
        }

        return $period;
    }

    private static function number(mixed $value, string $field): string
    {
        $value = is_string($value) ? str_replace([',', ' '], ['.', ''], trim($value)) : $value;
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 10_000_000) {
            throw ValidationException::withMessages([$field => __('house.water.invalid_number')]);
        }

        return (string) $value;
    }
}
