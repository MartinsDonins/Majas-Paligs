<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Livewire\House\WaterLoss;
use App\Models\AuditEntry;
use App\Models\WaterLossMonth;
use App\Services\House\WaterLossService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * WATER-001 "Ūdens zudumi": building_admin enters monthly house totals from the manager's bill; the loss (m³) and the
 * average per apartment are computed; residents see the trend (SVG + table), the neutral options for the 2027-01-01
 * decision and a payback estimate from their OWN assumptions. No apartment's data is stored or shown.
 */
beforeEach(function (): void {
    $this->b = houseBuilding('water-house');
    $this->resident = makeUser('water-resident@example.test');
    member($this->resident, $this->b, 1);
    $this->admin = makeUser('water-admin@example.test');
    grantRole($this->admin, $this->b, BuildingRoleType::BuildingAdmin);
    $this->elder = makeUser('water-elder@example.test');
    grantRole($this->elder, $this->b, BuildingRoleType::SectionElder, 1);
});

function houseWaterMonth(object $test, string $period, float $house, float $apartments, float $eur, int $count = 24, ?string $note = null): WaterLossMonth
{
    return inBuilding($test->b, fn () => app(WaterLossService::class)->save($test->admin, [
        'period' => $period, 'house_m3' => $house, 'apartments_m3' => $apartments, 'loss_eur' => $eur, 'apartments_count' => $count, 'note' => $note,
    ]));
}

it('computes the loss and the average per apartment, audits and refuses a duplicate month', function (): void {
    $m = houseWaterMonth($this, '2026-10', 400, 340, 96);

    expect((float) $m->loss_m3)->toBe(60.0)
        ->and($m->perApartmentEur())->toBe(4.0)
        ->and($m->lossPercent())->toBe(15.0)
        ->and($m->period->toDateString())->toBe('2026-10-01')
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'water_loss.create')->count()))->toBe(1);

    expect(fn () => houseWaterMonth($this, '2026-10', 1, 1, 1))->toThrow(ValidationException::class)
        ->and(fn () => houseWaterMonth($this, now()->addMonths(2)->format('Y-m'), 1, 1, 1))->toThrow(ValidationException::class)
        ->and(fn () => houseWaterMonth($this, '2026-09', -5, 1, 1))->toThrow(ValidationException::class);

    // The database refuses a second row for the month and a period that is not the first day.
    expect(fn () => inBuilding($this->b, fn () => WaterLossMonth::query()->create(['period' => '2026-10-01', 'house_m3' => 1, 'apartments_m3' => 1, 'loss_eur' => 1, 'apartments_count' => 1])))
        ->toThrow(QueryException::class);
});

it('lets only building_admin enter, correct or delete a month', function (): void {
    $m = houseWaterMonth($this, '2026-10', 400, 340, 96);
    $service = app(WaterLossService::class);

    expect(fn () => inBuilding($this->b, fn () => $service->save($this->elder, ['period' => '2026-09', 'house_m3' => 1, 'apartments_m3' => 1, 'loss_eur' => 1])))->toThrow(AuthorizationException::class)
        ->and(fn () => inBuilding($this->b, fn () => $service->save($this->resident, ['period' => '2026-09', 'house_m3' => 1, 'apartments_m3' => 1, 'loss_eur' => 1])))->toThrow(AuthorizationException::class)
        ->and(fn () => inBuilding($this->b, fn () => $service->delete($this->elder, $m)))->toThrow(AuthorizationException::class);

    $fixed = inBuilding($this->b, fn () => $service->save($this->admin, ['period' => '2026-10', 'house_m3' => '410,5', 'apartments_m3' => 340, 'loss_eur' => 100, 'apartments_count' => 25], $m));
    expect((float) $fixed->loss_m3)->toBe(70.5)->and($fixed->perApartmentEur())->toBe(4.0);
});

it('shows residents the trend, the table and the options — never the admin note', function (): void {
    houseWaterMonth($this, '2026-09', 380, 330, 72, note: 'Rēķins RNP Nr. 55-iekšējais');
    houseWaterMonth($this, '2026-10', 400, 340, 96);

    $this->actingAs($this->resident)->get('/b/water-house/water-loss')->assertOk()
        ->assertSee('data-testid="water-chart"', false)
        ->assertSee('data-testid="water-table"', false)
        ->assertSee('<svg', false)
        ->assertSee('10.2026')
        ->assertSee('4,00 €')
        ->assertSee(__('house.water.option.remote.title'))
        ->assertSee(__('house.water.disclaimer'))
        ->assertDontSee('iekšējais');
});

it('estimates the payback from house averages and the resident’s own inputs', function (): void {
    houseWaterMonth($this, '2026-10', 400, 340, 96);      // 4.00 € per apartment

    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(WaterLoss::class)
        ->assertSee(__('house.water.calc_enter'))
        ->set('meterCost', '60')
        ->set('yearlyFee', '6')
        ->set('reduction', '50')
        ->assertSee('Atmaksāšanās laiks: ~40 mēn.'));     // saving 2.00 − fee 0.50 = 1.50 €/month → 60 / 1.5

    expect(WaterLossService::payback(4.0, 60, 30, 50)['months'])->toBeNull()   // fee 2.50 ≥ saving 2.00
        ->and(WaterLossService::payback(4.0, 60, 0, 100)['months'])->toBe(15);
});

it('shows an empty state without data and a closed page while the module is off', function (): void {
    $this->actingAs($this->resident)->get('/b/water-house/water-loss')->assertOk()->assertSee(__('house.water.empty'))->assertSee(__('house.water.calc_no_data'));

    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['water' => false]])])->save();
    $this->actingAs($this->resident)->get('/b/water-house/water-loss')->assertNotFound();
});
