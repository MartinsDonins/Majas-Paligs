<?php

declare(strict_types=1);

namespace App\Livewire\House;

use App\Livewire\House\Concerns\HouseResident;
use App\Models\WaterLossMonth;
use App\Services\House\WaterLossService;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Ūdens zudumi" (WATER-001): the trend of the house's water-loss charge from the manager's bills (average per
 * apartment, loss share of the house meter), a table equivalent of the chart, the neutral options for the house's
 * water-metering decision due 2027-01-01 and a payback estimate the resident computes with their OWN assumptions
 * (meter price, yearly service fee, expected reduction). Never an apartment's own data — none is stored.
 */
#[Layout('layouts::app')]
final class WaterLoss extends Component
{
    use HouseResident;

    /** Price of one remote-read meter incl. installation, EUR (the resident's assumption; empty = not entered). */
    public string $meterCost = '';

    /** Yearly service / reading fee per apartment, EUR. */
    public string $yearlyFee = '';

    /** Expected reduction of the loss charge, %. */
    public string $reduction = '50';

    public function mount(): void
    {
        Gate::authorize('viewAny', WaterLossMonth::class);
    }

    public function render(WaterLossService $service): View
    {
        $rows = $service->series(24);
        $summary = $service->summary();
        $deadline = CarbonImmutable::parse('2027-01-01', 'Europe/Riga');

        $cost = self::num($this->meterCost);
        $fee = self::num($this->yearlyFee) ?? 0.0;
        $reduction = (int) max(0, min(100, (int) self::num($this->reduction)));
        $payback = $cost !== null && $summary['months'] > 0
            ? WaterLossService::payback($summary['avg_per_apartment'], $cost, $fee, $reduction)
            : null;

        return view('livewire.house.water-loss', [
            'building' => CurrentBuilding::get(),
            'rows' => $rows,
            'bars' => WaterLossService::chartBars($rows),
            'summary' => $summary,
            'payback' => $payback,
            'reductionValue' => $reduction,
            'daysToDeadline' => max(0, (int) now('Europe/Riga')->startOfDay()->diffInDays($deadline, false)),
        ])->title(__('house.water.title'));
    }

    private static function num(string $value): ?float
    {
        $value = str_replace([',', ' '], ['.', ''], trim($value));

        return is_numeric($value) && (float) $value >= 0 && (float) $value < 100_000 ? (float) $value : null;
    }
}
