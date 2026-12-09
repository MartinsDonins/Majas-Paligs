<?php

declare(strict_types=1);

use App\Enums\BuildingRoleType;
use App\Enums\PermitType;
use App\Models\ParkingLot;
use App\Services\Parking\PermitObservationService;
use App\Services\Parking\PermitService;
use Carbon\CarbonImmutable;
use Database\Seeders\LegalNoticeSeeder;

/*
 * R4 design pass (owner request 2026-12-09, "dizainam pamatā jābūt labi lietojamam telefonā, bet arī datorā lai var
 * administrēt"): the resident screens and the parking admin screens at a phone (390 px) and a desktop (1440 px) width —
 * no sideways page scroll, no JavaScript error. Full-page screenshots go to tests/Browser/Screenshots/r4-*.png
 * (git-ignored) for the before / after review (copied to storage/app/prodlike/r4-shots). Synthetic data only.
 */
beforeEach(function (): void {
    (new LegalNoticeSeeder)->run();
    $this->b = parkingHouse('design-house');
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['heating' => true, 'outages' => true, 'parking' => true]])])->save();
    inBuilding($this->b, fn () => ParkingLot::query()->create(['name' => 'Pagalms']));
    $this->admin = parkingResident($this->b, 1);
    $this->admin->forceFill(['email' => browserEmail('design-admin')])->save();
    grantRole($this->admin, $this->b, BuildingRoleType::BuildingAdmin);
    residentReports($this->b, 2, 'cold');
    residentReports($this->b, 6, 'cold');

    $officer = parkingOfficer($this->b);
    $vehicle = activeVehicle($this->b, 1, 'AB1234', $officer);
    inBuilding($this->b, function () use ($officer, $vehicle): void {
        $permits = app(PermitService::class);
        $today = CarbonImmutable::now('Europe/Riga')->startOfDay();
        $permits->issue($officer, apartment($this->b, 1), 'P-0101', PermitType::Main, $vehicle, $today, $today->addYear());
        $permits->issue($officer, apartment($this->b, 1), 'V-0101', PermitType::Guest, null, $today, $today->addYear());
        $guest = $permits->issue($officer, apartment($this->b, 5), 'V-0105', PermitType::Guest, null, $today, $today->addDays(20));
        foreach ([1, 3, 6] as $daysAgo) {
            app(PermitObservationService::class)->record($officer, $guest, 'XY0001', $today->subDays($daysAgo));
        }
    });
});

dataset('design screens', [
    'home' => ['/b/design-house', 'home'],
    'heating' => ['/b/design-house/heating', 'heating'],
    'parking' => ['/b/design-house/parking', 'parking'],
    'my permits' => ['/b/design-house/parking/mine', 'permits-mine'],
    'apartment' => ['/b/design-house/me', 'me'],
    'admin dashboard' => ['/admin/b/design-house', 'admin-dashboard'],
    'admin permits' => ['/admin/b/design-house/permits', 'admin-permits'],
    // R4 screens (new in this round, so they have no "before" shot).
    'parking guest tab' => ['/b/design-house/parking?tab=guest', 'parking-guest'],
    'admin quick entry' => ['/admin/b/design-house/permits-quick', 'admin-quick-entry'],
    'admin guest analytics' => ['/admin/b/design-house/parking-guests', 'admin-guest-analytics'],
]);

dataset('design widths', [
    'phone 390' => [390, 844],
    'desktop 1440' => [1440, 900],
]);

it('renders the resident and parking admin screens at phone and desktop widths', function (string $path, string $name, int $width, int $height): void {
    $this->actingAs($this->admin);
    steppedUp($this->admin, 'totp');

    $page = phone($path);
    $page->resize($width, $height);
    $page->wait(0.4);

    $page->assertNoJavaScriptErrors();
    assertNoHorizontalScroll($page, "{$path} @ {$width}px");
    $page->screenshot(filename: "r4-{$name}-{$width}");
})->with('design screens')->with('design widths');
