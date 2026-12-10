<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Services\House\WaterLossService;

/*
 * Round 5 "Ūdens zudumi" in real Chromium (CSP enforced): the server-rendered SVG trend with its table equivalent,
 * the neutral options and the payback estimate recalculated live from the resident's own inputs. No chart library,
 * no CSP violation, no JS error, no sideways scroll at 320 px.
 */
it('shows the water-loss trend and recalculates the payback live', function (): void {
    $b = houseBuilding('water-smoke', 1, 3);
    $admin = makeUser();
    grantRole($admin, $b, BuildingRoleType::BuildingAdmin);
    foreach ([['2026-08', 380, 330, 72], ['2026-09', 390, 335, 84], ['2026-10', 400, 340, 96]] as [$month, $house, $flats, $eur]) {
        inBuilding($b, fn () => app(WaterLossService::class)->save($admin, ['period' => $month, 'house_m3' => $house, 'apartments_m3' => $flats, 'loss_eur' => $eur, 'apartments_count' => 24]));
    }
    $resident = makeUser();
    member($resident, $b, 3);

    $this->actingAs($resident);
    $page = phone('/b/water-smoke/water-loss', enforceCsp: true, warm: true);
    recordCspViolations($page);
    $page->waitForText(__('house.water.trend_title'));

    expect($page->script('document.querySelectorAll("[data-testid=water-chart] svg rect").length'))->toBe(3);
    $page->click(__('house.water.table_toggle'));
    waitUntil($page, 'document.querySelector("[data-testid=water-table]").offsetParent !== null');
    $page->assertSee('4,00 €');

    $page->type('calc-cost', '60');
    $page->type('calc-fee', '6');
    waitUntil($page, 'document.querySelector("[data-testid=water-calc-result]").innerText.includes("mēn.")', 15);

    $page->resize(320, 720);
    assertNoHorizontalScroll($page, 'water 320');
    expect(cspViolations($page))->toBe([]);
    $page->assertNoJavaScriptErrors();
});
