<?php

declare(strict_types=1);

use App\Support\ResidentNav;

/*
 * Bottom bar (owner, 2026-12-10): never more than Sākums + two module slots + Vairāk; the slots go to Stāvvieta, then
 * Ziņas, then Siltums, then Māja, and whatever did not fit is listed on the Vairāk page.
 */
function navKeys(array $items): array
{
    return array_map(static fn (array $i): string => $i['key'], $items);
}

it('fills the two slots in priority order and moves the rest to Vairāk', function (): void {
    $b = parkingHouse('nav-all');
    $b->forceFill(['settings' => $b->settings->with(['modules' => ['heating' => true, 'outages' => true, 'announcements' => true, 'water' => true]])])->save();

    $nav = inBuilding($b->refresh(), fn () => ResidentNav::for($b));

    expect(navKeys($nav['bar']))->toBe(['parking', 'comms'])
        ->and(navKeys($nav['overflow']))->toBe(['heating', 'house']);
});

it('keeps heating in the bar while there is room', function (): void {
    $b = heatingHouse('nav-heat');
    $b->forceFill(['settings' => $b->settings->with(['modules' => ['polls' => true]])])->save();

    $nav = inBuilding($b->refresh(), fn () => ResidentNav::for($b));

    expect(navKeys($nav['bar']))->toBe(['comms', 'heating'])
        ->and($nav['bar'][0]['href'])->toEndWith('/b/nav-heat/polls')
        ->and($nav['overflow'])->toBe([]);
});

it('lists an overflow module on the Vairāk page and marks Vairāk active there', function (): void {
    $b = parkingHouse('nav-more');
    $b->forceFill(['settings' => $b->settings->with(['modules' => ['heating' => true, 'outages' => true, 'calendar' => true]])])->save();
    $resident = parkingResident($b->refresh(), 1);

    $this->actingAs($resident)->get('/b/nav-more/me')
        ->assertOk()
        ->assertSee('data-testid="more-section-heating"', false)
        ->assertDontSee('data-testid="more-section-parking"', false);

    $html = $this->actingAs($resident)->get('/b/nav-more/heating')->assertOk()->getContent();
    expect(substr_count((string) $html, 'aria-current="page"'))->toBeGreaterThanOrEqual(1)
        ->and($html)->toMatch('#href="[^"]*/b/nav-more/me"\s+aria-current="page"#');
});
