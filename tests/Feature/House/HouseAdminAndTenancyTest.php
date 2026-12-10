<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\BuildingRoleType;
use App\Filament\Manage\Pages\BuildingSettingsPage;
use App\Filament\Manage\Resources\HouseRequestResource;
use App\Filament\Manage\Resources\HouseRequestResource\Pages\ListHouseRequests;
use App\Filament\Manage\Resources\StairwellLogResource;
use App\Filament\Manage\Resources\WaterLossMonthResource;
use App\Filament\Manage\Resources\WaterLossMonthResource\Pages\ListWaterLossMonths;
use App\Models\AuditEntry;
use App\Models\HouseRequest;
use App\Models\HouseRequestSupport;
use App\Models\StairwellLogEntry;
use App\Models\WaterLossMonth;
use App\Services\House\HousePhotoStore;
use App\Services\House\HouseRequestService;
use App\Services\House\StairwellLogService;
use App\Services\House\WaterLossService;
use App\Tenancy\Exceptions\MissingBuildingContext;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Round 5 admin side and isolation: module toggles in Iestatījumi (audited), the Filament resources per role
 * (building_admin all, elder own stairwell, residents none), the "Māja" nav entry, and building A's requests / log /
 * water rows unreachable from building B (scope → 404, fail-closed without a context).
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->a = houseBuilding('r5-a');
    $this->b = houseBuilding('r5-b');
    $this->adminA = makeUser('r5-admin-a@example.test');
    grantRole($this->adminA, $this->a, BuildingRoleType::BuildingAdmin);
    $this->elderA1 = makeUser('r5-elder-a1@example.test');
    grantRole($this->elderA1, $this->a, BuildingRoleType::SectionElder, 1);
    $this->residentA = makeUser('r5-res-a@example.test');
    member($this->residentA, $this->a, 2);
    $this->residentA2 = makeUser('r5-res-a2@example.test');
    member($this->residentA2, $this->a, 15);
    $this->memberB = makeUser('r5-res-b@example.test');
    member($this->memberB, $this->b, 2);
    $this->adminB = makeUser('r5-admin-b@example.test');
    grantRole($this->adminB, $this->b, BuildingRoleType::BuildingAdmin);

    $jpeg = houseJpegWithExif(sys_get_temp_dir().'/r5-'.uniqid().'.jpg', 300, 200);
    $this->requestA = inBuilding($this->a, fn () => app(HouseRequestService::class)->create($this->residentA, apartment($this->a, 2), ['category' => 'lighting', 'details' => 'Nedeg spuldze'], $jpeg)->id);
    $this->requestA2 = inBuilding($this->a, fn () => app(HouseRequestService::class)->create($this->residentA2, apartment($this->a, 15), ['category' => 'cleaning'])->id);
    $this->logA = inBuilding($this->a, fn () => app(StairwellLogService::class)->create($this->residentA, ['kind' => 'found'], $jpeg)->id);
    inBuilding($this->a, fn () => app(WaterLossService::class)->save($this->adminA, ['period' => '2026-10', 'house_m3' => 400, 'apartments_m3' => 340, 'loss_eur' => 96]));
});

function r5Panel(object $test, $user, $building): void
{
    $test->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($building);
    app(StepUpService::class)->markFresh($user, 'totp');
}

it('switches the three modules on and off in Iestatījumi and audits the change', function (): void {
    $house = makeBuilding('r5-settings', 1, 1, open: true);
    $admin = makeUser('r5-settings@example.test');
    grantRole($admin, $house, BuildingRoleType::BuildingAdmin);
    r5Panel($this, $admin, $house);

    inBuilding($house, fn () => Livewire::actingAs($admin)->test(BuildingSettingsPage::class)
        ->assertSee(__('enum.module.requests'))
        ->assertSee(__('house.settings.stairwell_log_help'))
        ->set('data.module_requests', true)
        ->set('data.module_water', true)
        ->call('save')
        ->assertHasNoErrors());

    $modules = $house->refresh()->settings->modules;
    expect($modules)->toMatchArray(['requests' => true, 'stairwell_log' => false, 'water' => true])
        ->and(inBuilding($house, fn () => AuditEntry::query()->where('action', 'settings.update')->latest('id')->first()->data['changed']))->toContain('modules');
});

it('shows the "Māja" nav entry and the home card only when a round-5 module is on', function (): void {
    $this->actingAs($this->residentA)->get('/b/r5-a')->assertOk()
        ->assertSee('href="'.route('building.house', $this->a).'"', false)
        ->assertSee('data-testid="home-house-card"', false)
        ->assertSee('data-testid="deadline-water-link"', false);
    $this->actingAs($this->residentA)->get('/b/r5-a/house')->assertOk()
        ->assertSee('data-testid="hub-requests"', false)->assertSee('data-testid="hub-log"', false)->assertSee('data-testid="hub-water"', false);

    $plain = heatingHouse('r5-plain', 1, 1);
    $resident = makeUser('r5-plain@example.test');
    member($resident, $plain, 1);
    $this->actingAs($resident)->get('/b/r5-plain')->assertOk()
        ->assertDontSee(route('building.house', $plain), false)
        ->assertDontSee('data-testid="home-house-card"', false);
    $this->actingAs($resident)->get('/b/r5-plain/house')->assertNotFound();
});

it('lists the house’s requests for the admin, only the own stairwell for an elder, nothing for residents', function (): void {
    r5Panel($this, $this->adminA, $this->a);
    inBuilding($this->a, fn () => expect(HouseRequestResource::getEloquentQuery()->pluck('id')->all())->toContain($this->requestA, $this->requestA2)
        ->and(HouseRequestResource::canViewAny())->toBeTrue()
        ->and(WaterLossMonthResource::canViewAny())->toBeTrue()
        ->and(StairwellLogResource::canViewAny())->toBeTrue());
    $this->get('/admin/b/r5-a/house-requests')->assertOk()->assertSee(__('enum.house_category.lighting'));
    $this->get('/admin/b/r5-a/water-loss')->assertOk()->assertSee('data-testid="water-chart"', false);
    $this->get('/admin/b/r5-a/stairwell-log')->assertOk();

    r5Panel($this, $this->elderA1, $this->a);
    inBuilding($this->a, fn () => expect(HouseRequestResource::getEloquentQuery()->pluck('id')->all())->toBe([$this->requestA])
        ->and(StairwellLogResource::getEloquentQuery()->pluck('id')->all())->toBe([$this->logA])
        ->and(WaterLossMonthResource::canViewAny())->toBeFalse());
    $this->actingAs($this->residentA);
    inBuilding($this->a, fn () => expect(HouseRequestResource::canViewAny())->toBeFalse()->and(StairwellLogResource::canViewAny())->toBeFalse());
});

it('opens the stairwell log but not the water months for an elder (HTTP)', function (): void {
    steppedUp($this->elderA1);

    $this->actingAs($this->elderA1)->get('/admin/b/r5-a/stairwell-log')->assertOk();
    $this->actingAs($this->elderA1)->get('/admin/b/r5-a/water-loss')->assertForbidden();
});

it('marks a request as reported and builds the manager text from the admin table', function (): void {
    r5Panel($this, $this->adminA, $this->a);
    Filament::setTenant($this->a);

    inBuilding($this->a, fn () => Livewire::actingAs($this->adminA)->test(ListHouseRequests::class)
        ->callTableAction('markReported', $this->requestA, ['manager_ref' => 'RNP-2026-501', 'reported_at' => '2026-12-01'])
        ->assertHasNoTableActionErrors()
        ->mountTableAction('managerText', $this->requestA2)
        ->assertMountedActionModalSee('Skar 1 dzīvokli.'));

    $request = inBuilding($this->a, fn () => HouseRequest::query()->findOrFail($this->requestA));
    expect($request->manager_ref)->toBe('RNP-2026-501')->and($request->status->value)->toBe('reported');
});

it('lets the admin enter a water month from the Filament table', function (): void {
    r5Panel($this, $this->adminA, $this->a);

    inBuilding($this->a, fn () => Livewire::actingAs($this->adminA)->test(ListWaterLossMonths::class)
        ->callTableAction('create', null, ['period' => '2026-11', 'house_m3' => '420', 'apartments_m3' => '350', 'loss_eur' => '110', 'apartments_count' => 24])
        ->assertHasNoTableActionErrors());

    expect(inBuilding($this->a, fn () => WaterLossMonth::query()->where('period', '2026-11-01')->value('loss_m3')))->toBe('70.000');
});

it('keeps building A rows unreachable from building B (scope → 404, fail-closed without context)', function (): void {
    $this->actingAs($this->memberB)->get('/b/r5-b/requests/'.$this->requestA)->assertNotFound();

    $photo = (fn () => URL::temporarySignedRoute('building.house-photo', now()->addMinutes(5), ['building' => 'r5-b', 'type' => 'requests', 'id' => $this->requestA]))();
    steppedUp($this->adminB);
    $this->actingAs($this->adminB)->get($photo)->assertNotFound();
    $logPhoto = URL::temporarySignedRoute('building.house-photo', now()->addMinutes(5), ['building' => 'r5-b', 'type' => 'log', 'id' => $this->logA]);
    $this->actingAs($this->adminB)->get($logPhoto)->assertNotFound();

    // A member of B on A's pages: 404 like an unknown slug.
    foreach (['/b/r5-a/house', '/b/r5-a/requests', '/b/r5-a/requests/'.$this->requestA, '/b/r5-a/log', '/b/r5-a/water-loss'] as $path) {
        $this->actingAs($this->memberB)->get($path)->assertNotFound();
    }

    foreach ([HouseRequest::class, HouseRequestSupport::class, StairwellLogEntry::class, WaterLossMonth::class] as $model) {
        expect(fn () => $model::query()->count())->toThrow(MissingBuildingContext::class);
    }
    expect(inBuilding($this->b, fn () => HouseRequest::query()->count() + StairwellLogEntry::query()->count() + WaterLossMonth::query()->count()))->toBe(0);

    // The A photo URL works in A for its reporter (sanity: the 404 above is the scope, not a broken link).
    $own = inBuilding($this->a, fn () => HousePhotoStore::url('requests', $this->requestA));
    $this->actingAs($this->residentA)->get($own)->assertOk();
});

it('rejects cross-building child rows in the database (composite FKs)', function (): void {
    $apartmentB = apartment($this->b, 1)->id;
    $sectionB = section($this->b, 1)->id;
    // Each insert in its own savepoint, so the first failure does not abort the test transaction for the second.
    $supportIntoB = fn () => DB::transaction(fn () => DB::table('house_request_supports')->insert([
        'building_id' => $this->b->id, 'house_request_id' => $this->requestA, 'apartment_id' => $apartmentB, 'created_at' => now(),
    ]));
    $logIntoForeignSection = fn () => DB::transaction(fn () => DB::table('stairwell_log_entries')->insert([
        'id' => strtolower((string) Str::ulid()), 'building_id' => $this->a->id, 'section_id' => $sectionB,
        'kind' => 'damage', 'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));

    expect($supportIntoB)->toThrow(QueryException::class);
    expect($logIntoForeignSection)->toThrow(QueryException::class);
});
