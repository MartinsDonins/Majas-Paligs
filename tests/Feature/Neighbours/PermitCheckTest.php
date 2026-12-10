<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\BuildingRoleType;
use App\Enums\PermitType;
use App\Enums\VehicleStatus;
use App\Filament\Manage\Pages\BuildingSettingsPage;
use App\Filament\Manage\Pages\PermitCheckPage;
use App\Models\AuditEntry;
use App\Models\Permit;
use App\Models\Vehicle;
use App\Services\Parking\PermitListCheck;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * PARK-023 "Pārbaudīt sarakstu": main permits whose car is no longer active, cars on 2+ active permits, expired
 * permits still bound to a car, apartments over the house's main-permit allowance — permit / apartment numbers and
 * aliases only, never a plate; staff only. Plus the round 5 settings: all three neighbour tools OFF by default, changed
 * only by building_admin with a fresh step-up, audited. Synthetic data only.
 */
beforeEach(function (): void {
    $this->b = parkingHouse('check-house');
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
});

function rawPermit(array $attrs): Permit
{
    return Permit::query()->create($attrs + ['status' => 'active', 'valid_from' => now()->subMonth()->toDateString()]);
}

it('finds the four kinds of problems and shows no plates', function (): void {
    $ok = permittedVehicle($this->b, 1, 'AA1111', $this->officer, 'P-001');
    $shared = permittedVehicle($this->b, 2, 'BB2222', $this->officer, 'P-002');
    $gone = permittedVehicle($this->b, 3, 'CC3333', $this->officer, 'P-003');
    $expired = activeVehicle($this->b, 4, 'DD4444', $this->officer);
    $second = activeVehicle($this->b, 2, 'EE5555', $this->officer);

    inBuilding($this->b, function () use ($shared, $gone, $expired, $second): void {
        rawPermit(['apartment_id' => apartment($this->b, 2)->id, 'number' => 'V-002', 'type' => PermitType::Guest, 'vehicle_id' => $shared->id]);
        rawPermit(['apartment_id' => apartment($this->b, 2)->id, 'number' => 'P-002B', 'type' => PermitType::Main, 'vehicle_id' => $second->id]);
        rawPermit(['apartment_id' => apartment($this->b, 4)->id, 'number' => 'P-004', 'type' => PermitType::Main, 'vehicle_id' => $expired->id,
            'valid_from' => now()->subYear()->toDateString(), 'valid_to' => CarbonImmutable::now('Europe/Riga')->subDays(3)->toDateString()]);
        Vehicle::query()->whereKey($gone->id)->update(['status' => VehicleStatus::Pending->value]);
        // An EXPIRED permit whose car is still active with no current permit; and one whose car has a new permit.
        $lapsed = activeVehicle($this->b, 3, 'FF6666', $this->officer);
        rawPermit(['apartment_id' => apartment($this->b, 3)->id, 'number' => 'P-OLD3', 'type' => PermitType::Main, 'vehicle_id' => $lapsed->id,
            'status' => 'expired', 'valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->subMonth()->toDateString()]);
        rawPermit(['apartment_id' => apartment($this->b, 1)->id, 'number' => 'P-OLD1', 'type' => PermitType::Main, 'vehicle_id' => Vehicle::query()->where('apartment_id', apartment($this->b, 1)->id)->value('id'),
            'status' => 'expired', 'valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->subMonth()->toDateString()]);
    });

    $lists = inBuilding($this->b, fn () => app(PermitListCheck::class)->run());

    expect(array_column($lists['without_car'], 'number'))->toBe(['P-003'])
        ->and($lists['shared_car'])->toHaveCount(1)
        ->and($lists['shared_car'][0]['permits'])->toEqualCanonicalizing(['P-002', 'V-002'])
        ->and(array_column($lists['expired_bound'], 'number'))->toBe(['P-004', 'P-OLD3'])
        ->and($lists['over_count'])->toBe([['apartment' => '2', 'count' => 2, 'allowed' => 1]]);

    $this->actingAs($this->officer);
    app(StepUpService::class)->markFresh($this->officer, 'totp');
    $this->get('/admin/b/check-house/parking-permit-check')->assertOk()
        ->assertSee('P-003')->assertSee('P-004')
        ->assertDontSee('CC3333')->assertDontSee('BB2222')->assertDontSee('DD4444');

    neighbourFeatures($this->b, [], ['main_per_apartment' => 2]);
    expect(inBuilding($this->b->refresh(), fn () => app(PermitListCheck::class)->run()['over_count']))->toBe([]);
    expect($ok)->toBeInstanceOf(Vehicle::class);
});

it('is staff-only', function (): void {
    $resident = parkingResident($this->b, 1);
    $this->actingAs($resident);
    app(StepUpService::class)->markFresh($resident, 'email');
    expect($this->get('/admin/b/check-house/parking-permit-check')->status())->toBeIn([302, 403]);
    expect(inBuilding($this->b, fn () => PermitCheckPage::canAccess()))->toBeFalse();
});

it('keeps the neighbour tools off by default and changes them only with a fresh step-up (audited)', function (): void {
    $admin = makeUser('admin@example.test');
    grantRole($admin, $this->b, BuildingRoleType::BuildingAdmin);
    expect($this->b->settings->parkingFeatures)->toBe(['owner_notice' => false, 'problem_reports' => false, 'guest_passes' => false])
        ->and($this->b->settings->parkingLimits)->toBe(['guest_pass_month' => 10, 'guest_pass_active' => 2, 'main_per_apartment' => 1]);

    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($this->b);

    inBuilding($this->b, fn () => Livewire::actingAs($admin)->test(BuildingSettingsPage::class)
        ->set('data.feature_guest_passes', true)->call('save'));
    expect($this->b->refresh()->settings->parkingFeature('guest_passes'))->toBeFalse();

    app(StepUpService::class)->markFresh($admin, 'totp');
    inBuilding($this->b, fn () => Livewire::actingAs($admin)->test(BuildingSettingsPage::class)
        ->set('data.feature_guest_passes', true)->set('data.limit_guest_pass_month', 5)->call('save')->assertHasNoErrors());

    $s = $this->b->refresh()->settings;
    expect($s->parkingFeature('guest_passes'))->toBeTrue()->and($s->parkingFeature('owner_notice'))->toBeFalse()
        ->and($s->parkingLimits['guest_pass_month'])->toBe(5);
    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'settings.update')->latest('id')->first());
    expect($audit->data['changed'])->toContain('parking_features')->toContain('parking_limits');
});
