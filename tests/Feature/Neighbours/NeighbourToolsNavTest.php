<?php

declare(strict_types=1);

use App\Enums\ParkingReportCategory;
use App\Livewire\Parking\Lookup;
use App\Services\Parking\OwnerNoticeService;
use App\Support\ParkingTools;
use App\Support\ResidentNav;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * PARK-024 — where residents find the round 5 parking tools without crowding the bottom bar: the "Stāvvieta" page hosts
 * "Viesa caurlaide" / "Paziņot īpašniekam" / "Ziņot par pārkāpumu" under "Atrodi caurlaidi"; Home and Vairāk list
 * them as one card; the bar keeps Sākums · two module slots · Vairāk. A link is shown only where its page answers
 * (resident parking live + the house toggle), so nothing leads to a 404.
 */
function toolKeys(array $tools): array
{
    return array_map(static fn (array $t): string => $t['key'], $tools);
}

it('lists only the switched-on tools, in the owner\'s order, and none without resident parking', function (): void {
    $b = neighbourFeatures(parkingHouse('tools-order'), ['problem_reports', 'owner_notice', 'guest_passes']);
    expect(inBuilding($b, fn () => toolKeys(ParkingTools::for($b))))->toBe(['pass', 'notify', 'report']);

    $b = neighbourFeatures($b, ['owner_notice']);
    expect(inBuilding($b, fn () => toolKeys(ParkingTools::for($b))))->toBe(['notify']);

    $noModule = neighbourFeatures(parkingHouse('tools-nomodule', module: false), ['owner_notice', 'guest_passes']);
    expect(inBuilding($noModule, fn () => ParkingTools::for($noModule)))->toBe([]);

    $l1 = neighbourFeatures(parkingHouse('tools-l1', level: 1), ['owner_notice']);
    expect(inBuilding($l1, fn () => ParkingTools::for($l1)))->toBe([]);
});

it('renders no tools card anywhere while every toggle is off (the R4 pages stay as they were)', function (): void {
    $b = parkingHouse('tools-off');
    $resident = parkingResident($b, 1);

    foreach (['/b/tools-off', '/b/tools-off/me', '/b/tools-off/parking'] as $path) {
        $this->actingAs($resident)->get($path)->assertOk()->assertDontSee('data-testid="neighbour-links"', false);
    }
});

it('hosts the tools on the parking page, Home and Vairāk — the bottom bar does not grow', function (): void {
    $b = neighbourFeatures(parkingHouse('tools-on'), ['owner_notice', 'problem_reports', 'guest_passes']);
    $resident = parkingResident($b, 1);

    $parking = (string) $this->actingAs($resident)->get('/b/tools-on/parking')->assertOk()
        ->assertSee('data-context="parking"', false)
        ->assertSee(__('neighbours.tools.notify'))->assertSee(__('neighbours.tools.report'))->assertSee(__('neighbours.tools.pass'))
        ->assertSee(__('neighbours.tools.pass_hint'))
        ->getContent();
    // Order on the page: guest pass → notify → report.
    expect(strpos($parking, 'data-testid="tool-pass"'))->toBeLessThan(strpos($parking, 'data-testid="tool-notify"'))
        ->and(strpos($parking, 'data-testid="tool-notify"'))->toBeLessThan(strpos($parking, 'data-testid="tool-report"'));

    $this->actingAs($resident)->get('/b/tools-on')->assertOk()
        ->assertSee('data-context="home"', false)
        ->assertSee('href="'.route('building.parking.notify', $b).'"', false);

    $this->actingAs($resident)->get('/b/tools-on/me')->assertOk()
        ->assertSee('data-context="more"', false)
        ->assertSee('data-testid="tool-lookup"', false)
        ->assertSee('href="'.route('building.parking.guest-passes', $b).'"', false);

    $nav = inBuilding($b, fn () => ResidentNav::for($b));
    expect(count($nav['bar']))->toBeLessThanOrEqual(ResidentNav::SLOTS);

    // The new pages keep "Stāvvieta" active in the bar.
    $html = (string) $this->actingAs($resident)->get('/b/tools-on/parking/notify')->assertOk()->getContent();
    expect($html)->toMatch('#href="[^"]*/b/tools-on/parking"\s+aria-current="page"#');
});

it('shows the owner the latest neighbour notice about their car on Home — reason and time, never who sent it', function (): void {
    Notification::fake();
    $b = neighbourFeatures(parkingHouse('tools-notice'), ['owner_notice']);
    $officer = parkingOfficer($b, 'officer@example.test');
    permittedVehicle($b, 5, 'AB1234', $officer);
    $owner = parkingResident($b, 5);
    $reporter = parkingResident($b, 1);

    inBuilding($b, fn () => app(OwnerNoticeService::class)->notify($reporter, apartment($b, 1), 'AB1234', ParkingReportCategory::Alarm, 'Skan jau ilgi'));

    $this->actingAs($owner)->get('/b/tools-notice')->assertOk()
        ->assertSee('data-testid="tools-notices"', false)
        ->assertSee(ParkingReportCategory::Alarm->label())
        ->assertDontSee('AB1234')->assertDontSee('Skan jau ilgi');

    $this->actingAs($reporter)->get('/b/tools-notice')->assertOk()->assertDontSee('data-testid="tools-notices"', false);
});

it('offers "Paziņot šī auto īpašniekam" after a registered lookup only while owner notices are on', function (): void {
    $b = neighbourFeatures(parkingHouse('tools-result'), ['owner_notice']);
    $officer = parkingOfficer($b, 'officer@example.test');
    permittedVehicle($b, 5, 'AB1234', $officer);
    $resident = parkingResident($b, 1);

    inBuilding($b, fn () => Livewire::actingAs($resident)->test(Lookup::class)
        ->call('check', 'AB1234')->assertSet('registered', true)
        ->assertSeeHtml('data-testid="result-notify-owner"')
        ->call('again')
        ->call('check', 'XY9876')->assertSet('registered', false)
        ->assertDontSeeHtml('data-testid="result-notify-owner"'));

    $b = neighbourFeatures($b, []);
    inBuilding($b, fn () => Livewire::actingAs($resident)->test(Lookup::class)
        ->call('check', 'AB1234')->assertSet('registered', true)
        ->assertDontSeeHtml('data-testid="result-notify-owner"'));
});
