<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\ObservationSource;
use App\Enums\PermitStatus;
use App\Enums\PermitType;
use App\Enums\VehicleStatus;
use App\Filament\Manage\Pages\PermitQuickEntryPage;
use App\Filament\Manage\Resources\PermitResource\Pages\ListPermits;
use App\Models\Building;
use App\Models\Permit;
use App\Models\PermitPlateObservation;
use App\Models\Vehicle;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\PermitQuickEntryService;
use App\Services\Parking\PermitService;
use App\Services\Parking\VehicleRegistry;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * R4 (owner request 2026-12-09) "Caurlaides — ātrā ievade" + "Pievienot auto" on the permit list: one transaction per
 * permit through the existing services (plates sealed + blind index), main = first plate bound and further plates as
 * apartment cars, guest = observations only, warnings for duplicate numbers / plates, Enter saves and clears, gate L1
 * (explanation card + wizard link below it). Synthetic plates and numbers only.
 */
beforeEach(function (): void {
    $this->b = parkingHouse('quick-house', level: 1);
    $this->officer = parkingOfficer($this->b, 'quick-officer@example.test');
});

function quick($test): PermitQuickEntryService
{
    return app(PermitQuickEntryService::class);
}

function quickPage($test, ?Building $b = null)
{
    $b ??= $test->b;
    $test->actingAs($test->officer);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($b);
    app(StepUpService::class)->markFresh($test->officer, 'totp');

    return Livewire::actingAs($test->officer)->test(PermitQuickEntryPage::class);
}

it('saves a main permit with its car bound and extra plates as apartment cars, in one go', function (): void {
    $r = inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 3), 'p-0003', PermitType::Main, ['ab 1234', 'CD-5678', ''], CarbonImmutable::parse('2027-12-31')));

    inBuilding($this->b, function () use ($r): void {
        $permit = Permit::query()->sole();
        expect($permit->number)->toBe('P-0003')->and($permit->type)->toBe(PermitType::Main)
            ->and($permit->valid_to->toDateString())->toBe('2027-12-31')
            ->and($r['vehicles_created'])->toBe(2)
            ->and(Vehicle::query()->active()->where('apartment_id', apartment($this->b, 3)->id)->count())->toBe(2)
            ->and(app(VehicleRegistry::class)->plateOf(Vehicle::query()->findOrFail($permit->vehicle_id)))->toBe('AB1234');
    });
});

it('saves a guest permit with plates as observations only (never bound)', function (): void {
    $r = inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 4), 'V-0004', PermitType::Guest, ['XY0001', 'XY0002'], null));

    inBuilding($this->b, function () use ($r): void {
        $permit = Permit::query()->sole();
        expect($permit->vehicle_id)->toBeNull()->and($r['observations'])->toBe(2)
            ->and(Vehicle::query()->count())->toBe(0)
            ->and(PermitPlateObservation::query()->where('source', ObservationSource::Officer->value)->count())->toBe(2);
    });
});

it('reuses a car already registered in the apartment and refuses a car of another apartment (nothing stored)', function (): void {
    activeVehicle($this->b, 3, 'AB1234', $this->officer);
    activeVehicle($this->b, 9, 'ZZ9999', $this->officer);

    $r = inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 3), 'P-1', PermitType::Main, ['AB1234'], null));
    expect($r['vehicles_reused'])->toBe(1)->and($r['vehicles_created'])->toBe(0);

    expect(fn () => inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 3), 'P-2', PermitType::Main, ['QQ1111', 'ZZ9999'], null)))
        ->toThrow(ParkingActionFailed::class, 'conflict');
    inBuilding($this->b, fn () => expect(Permit::query()->count())->toBe(1)->and(Vehicle::query()->count())->toBe(2));
});

it('activates a pending declaration of the same plate instead of duplicating it', function (): void {
    $resident = parkingResident(parkingHouse('quick-l2', level: 2), 1); // unrelated house: declarations need L2
    $b2 = Building::query()->where('slug', 'quick-l2')->firstOrFail();
    $officer2 = parkingOfficer($b2);
    inBuilding($b2, fn () => app(VehicleRegistry::class)->declare($resident, apartment($b2, 1), 'EF3333'));

    $r = inBuilding($b2, fn () => quick($this)->save($officer2, apartment($b2, 1), 'P-9', PermitType::Main, ['EF3333'], null));
    expect($r['vehicles_reused'])->toBe(1);
    inBuilding($b2, fn () => expect(Vehicle::query()->sole()->status)->toBe(VehicleStatus::Active));
});

it('warns about duplicate numbers and plate typos with codes only — never whether a plate is registered', function (): void {
    activeVehicle($this->b, 9, 'ZZ9999', $this->officer);
    activeVehicle($this->b, 3, 'AB1234', $this->officer);
    inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 5), 'V-5', PermitType::Guest, [], null));

    $w = inBuilding($this->b, fn () => quick($this)->check(apartment($this->b, 3), 'v-5', PermitType::Guest, ['ZZ9999', 'zz 9999', '!!']));
    expect($w['errors'])->toContain('number_elsewhere')->toContain('plate_twice')->toContain('invalid_plate')
        ->and(json_encode($w))->not->toContain('ZZ9999')->not->toContain('"9"');

    $main = inBuilding($this->b, fn () => quick($this)->check(apartment($this->b, 3), 'V-5', PermitType::Main, ['ZZ9999']));
    expect($main['notes'])->toContain('number_other_type');

    // A car of ANOTHER apartment, a car of THIS apartment and an unknown car look exactly the same before saving: the
    // live check is no plate ↔ apartment oracle (RevealService stays the only route).
    $answers = collect(['ZZ9999', 'AB1234', 'QQ0000'])->map(fn (string $p) => inBuilding($this->b, fn () => quick($this)->check(apartment($this->b, 3), 'P-77', PermitType::Main, [$p])));
    expect($answers->unique(fn ($a) => json_encode($a))->count())->toBe(1);
});

it('saves on Enter in the page, clears for the next permit and keeps type + end date', function (): void {
    inBuilding($this->b, fn () => quickPage($this)
        ->set('data.number', 'V-77')
        ->set('data.type', 'guest')
        ->set('data.apartment', '7')
        ->set('data.valid_to', '2027-06-30')
        ->set('data.plate_1', 'GH4444')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('data.number', null)
        ->assertSet('data.plate_1', null)
        ->assertSet('data.type', 'guest')
        ->assertSet('data.valid_to', '2027-06-30')
        ->assertSet('savedCount', 1)
        ->assertSee(__('parking.quick.saved', ['number' => 'V-77', 'apartment' => 7]))
        ->assertDontSee('GH4444'));

    inBuilding($this->b, fn () => expect(Permit::query()->sole()->status)->toBe(PermitStatus::Active)
        ->and(PermitPlateObservation::query()->count())->toBe(1));
});

it('shows live warnings and refuses an unknown apartment', function (): void {
    inBuilding($this->b, fn () => quick($this)->save($this->officer, apartment($this->b, 5), 'P-5', PermitType::Main, ['AB0005'], null));

    inBuilding($this->b, fn () => quickPage($this)
        ->set('data.number', 'P-5')
        ->set('data.apartment', '6')
        ->assertSee(__('parking.quick.warn.number_elsewhere'))
        ->set('data.apartment', '999')
        ->set('data.plate_1', 'AB1111')
        ->call('save')
        ->assertHasErrors(['data.apartment']));
});

it('shows only the explanation card and the wizard link below parking gate L1', function (): void {
    $b0 = parkingHouse('quick-l0', level: 0);
    $this->officer = parkingOfficer($b0, 'quick-l0@example.test');

    inBuilding($b0, fn () => quickPage($this, $b0)
        ->assertSee(__('parking.quick.gate.title'))
        ->assertSee(__('import.gate.open_wizard'))
        ->assertDontSee(__('parking.quick.save')));

    expect(inBuilding($b0, fn () => PermitQuickEntryPage::shouldRegisterNavigation()))->toBeFalse()
        ->and(inBuilding($this->b, function () {
            $this->actingAs($this->officer = parkingOfficer($this->b));

            return PermitQuickEntryPage::shouldRegisterNavigation();
        }))->toBeTrue();
});

it('is not open to residents or section elders', function (): void {
    $resident = parkingResident($this->b, 1);
    $this->actingAs($resident);
    app(StepUpService::class)->markFresh($resident, 'email');

    $this->get('/admin/b/quick-house/permits-quick')->assertForbidden();
});

it('adds a car inline from the permit list, optionally bound to the main permit', function (): void {
    $car = activeVehicle($this->b, 3, 'AB1234', $this->officer);
    $permit = inBuilding($this->b, fn () => app(PermitService::class)->issue($this->officer, apartment($this->b, 3), 'P-3', PermitType::Main, $car, CarbonImmutable::now('Europe/Riga')));

    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($this->b);
    app(StepUpService::class)->markFresh($this->officer, 'totp');

    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListPermits::class)
        ->callTableAction('addVehicle', $permit, ['plate' => 'cd 5678', 'bind' => true])
        ->assertHasNoTableActionErrors());

    inBuilding($this->b, function () use ($permit): void {
        $new = Permit::query()->active()->where('number', 'P-3')->sole();
        expect((int) $new->id)->not->toBe((int) $permit->id)
            ->and(app(VehicleRegistry::class)->plateOf(Vehicle::query()->findOrFail($new->vehicle_id)))->toBe('CD5678')
            ->and(Permit::query()->findOrFail($permit->id)->status)->toBe(PermitStatus::Returned)
            ->and(Vehicle::query()->active()->count())->toBe(2);
    });
});

it('defaults the end date to the end of this year, or of next year in November / December', function (): void {
    expect(PermitQuickEntryPage::defaultValidTo(CarbonImmutable::parse('2026-05-10')))->toBe('2026-12-31')
        ->and(PermitQuickEntryPage::defaultValidTo(CarbonImmutable::parse('2026-12-09')))->toBe('2027-12-31');
});
