<?php

declare(strict_types=1);

use App\Enums\PermitType;
use App\Models\ParkingLot;
use App\Models\Permit;
use App\Models\PermitPlateObservation;
use App\Services\Parking\PermitService;
use Carbon\CarbonImmutable;
use Database\Seeders\LegalNoticeSeeder;

/*
 * R4 (owner request 2026-12-09) in real Chromium with the app's CSP enforced: the resident "Atrodi caurlaidi" (plate →
 * "Ir caurlaide"; tab "Viesa caurlaide" → "Paldies, atzīmēts") without a plate in any Livewire snapshot, and the
 * officer's "Caurlaides — ātrā ievade" where Enter saves, clears the fields and puts the cursor back on the number.
 * Synthetic plates and numbers only.
 */
beforeEach(function (): void {
    (new LegalNoticeSeeder)->run();
    $this->b = parkingHouse('r4-park');
    inBuilding($this->b, fn () => ParkingLot::query()->create(['name' => 'Pagalms']));
    $this->officer = parkingOfficer($this->b, browserEmail('r4-officer'));
    $this->resident = parkingResident($this->b, 1);
    activeVehicle($this->b, 9, 'AB1234', $this->officer);
    inBuilding($this->b, fn () => app(PermitService::class)->issue($this->officer, apartment($this->b, 5), 'V-0105', PermitType::Guest, null, CarbonImmutable::now('Europe/Riga')->subDay()));
});

function r4SnapshotsContain(object $page, string $needle): bool
{
    return (bool) $page->script('[...document.querySelectorAll("[wire\\\\:snapshot]")].some(e => e.getAttribute("wire:snapshot").toUpperCase().replace(/[\\s-]/g, "").includes("'.$needle.'"))');
}

it('finds a permit by plate and records a guest-permit report on a phone', function (): void {
    $this->actingAs($this->resident);
    $page = phone('/b/r4-park/parking', enforceCsp: true);
    recordCspViolations($page);
    $page->waitForText(__('parking.lookup.question'));

    $page->type('lookup-plate', 'ab-1234')->click('form[data-method=check] button[type=submit]')->waitForText(__('parking.lookup.registered'));
    $page->assertDontSee('Dz. 9')->assertNoJavaScriptErrors();
    expect(r4SnapshotsContain($page, 'AB1234'))->toBeFalse();

    $page->click('[data-testid="find-tab-guest"]')->waitForText(__('parking.guest.question'));
    $page->type('[data-testid="guest-number"]', 'v-0105')->type('guest-plate', 'xy 9876')
        ->click('form[data-method=reportGuest] button[type=submit]')
        ->waitForText(__('parking.guest.thanks'));
    $page->assertSee(__('parking.guest.permit_found'))->assertNoJavaScriptErrors();
    expect(r4SnapshotsContain($page, 'XY9876'))->toBeFalse()
        ->and(cspViolations($page))->toBe([]);
    assertNoHorizontalScroll($page, 'guest report');

    expect(inBuilding($this->b, fn () => PermitPlateObservation::query()->where('source', 'resident')->count()))->toBe(1);
});

it('saves paper permits one after another with Enter in the quick entry', function (): void {
    $this->actingAs($this->officer);
    steppedUp($this->officer, 'totp');

    $page = phone('/admin/b/r4-park/permits-quick');
    $page->resize(1280, 900);
    $page->waitForText(__('parking.quick.save'));

    $page->type('[data-testid="quick-number"]', 'p-0003')
        ->type('[data-testid="quick-apartment"]', '3')
        ->type('[data-testid="quick-plate-1"]', 'cd 5678')
        ->keys('[data-testid="quick-plate-1"]', 'Enter');
    $page->waitForText(__('parking.quick.saved', ['number' => 'P-0003', 'apartment' => 3]));
    waitUntil($page, 'document.querySelector("[data-testid=quick-number]").value === "" && document.activeElement === document.querySelector("[data-testid=quick-number]")', 10);

    // The next one — a guest permit: type stays selectable, Enter again.
    $page->click(__('parking.quick.type_guest'));
    $page->wait(1); // the type toggle is a live field: let its round trip land before typing the next number
    $page->type('[data-testid="quick-number"]', 'V-0007')->type('[data-testid="quick-apartment"]', '7')
        ->keys('[data-testid="quick-apartment"]', 'Enter');
    $page->waitForText(__('parking.quick.saved', ['number' => 'V-0007', 'apartment' => 7]));
    $page->assertNoJavaScriptErrors()->assertDontSee('CD5678');

    expect(inBuilding($this->b, fn () => Permit::query()->whereIn('number', ['P-0003', 'V-0007'])->count()))->toBe(2);

    $page->resize(390, 844);
    assertNoHorizontalScroll($page, 'quick entry @ 390');
});
