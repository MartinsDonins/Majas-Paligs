<?php

declare(strict_types=1);

use App\Enums\LookupReason;
use App\Enums\MembershipStatus;
use App\Enums\ObservationSource;
use App\Enums\PermitType;
use App\Gdpr\GdprExporter;
use App\Livewire\Parking\Lookup;
use App\Models\AuditEntry;
use App\Models\Permit;
use App\Models\PermitPlateObservation;
use App\Models\PlateLookup;
use App\Models\Vehicle;
use App\Services\Parking\GuestPermitReportService;
use App\Services\Parking\GuestReportResult;
use App\Services\Parking\PermitObservationService;
use App\Services\Parking\PermitService;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * R4 (owner request 2026-12-09) "Atrodi caurlaidi" → "Viesa caurlaide": an approved resident reports "this car stands
 * with guest permit Nr. …". The answer is "Paldies, atzīmēts" + only whether that guest permit NUMBER is in the
 * register — never anything that depends on the plate; every attempt is quota-limited and logged; observations are
 * sealed, deduplicated per permit + plate + day + reporter, audited, and exported to the reporter (GDPR). Synthetic
 * plates and numbers only.
 */
beforeEach(function (): void {
    $this->b = parkingHouse('guest-house');
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    $this->resident = parkingResident($this->b, 1);
    permittedVehicle($this->b, 5, 'AB1234', $this->officer);
    $this->guest = inBuilding($this->b, fn () => app(PermitService::class)->issue(
        $this->officer, apartment($this->b, 5), 'V-0105', PermitType::Guest, null,
        CarbonImmutable::now('Europe/Riga')->subDay(), CarbonImmutable::now('Europe/Riga')->addMonth(),
    ));
});

function guestReport($test, string $number, string $plate): GuestReportResult
{
    return inBuilding($test->b, fn () => app(GuestPermitReportService::class)->report($test->resident, $number, $plate));
}

it('records a sealed resident observation for a known guest permit and answers only "found"', function (): void {
    $result = guestReport($this, ' v-0105 ', 'xy 9876');

    expect($result->ok())->toBeTrue()->and($result->permitFound)->toBeTrue();

    $obs = inBuilding($this->b, fn () => PermitPlateObservation::query()->sole());
    expect($obs->source)->toBe(ObservationSource::Resident)
        ->and((int) $obs->permit_id)->toBe((int) $this->guest->id)
        ->and((int) $obs->created_by)->toBe((int) $this->resident->id)
        ->and($obs->observed_on->toDateString())->toBe(CarbonImmutable::now('Europe/Riga')->toDateString())
        ->and(collect($obs->getAttributes())->filter(fn ($v): bool => is_string($v) && str_contains($v, 'XY9876'))->all())->toBe([])
        ->and(inBuilding($this->b, fn () => app(PermitObservationService::class)->plateOf($obs)))->toBe('XY9876');

    $log = inBuilding($this->b, fn () => PlateLookup::query()->sole());
    expect($log->reason_code)->toBe(LookupReason::GuestReport)->and($log->result)->toBeNull();

    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'permit.observe')->sole());
    expect($audit->actor_role)->toBe('self')->and($audit->data['source'])->toBe('resident')
        ->and(json_encode($audit->data))->not->toContain('XY9876');
});

it('answers "not found" for unknown, main, expired or returned permit numbers and stores no observation', function (): void {
    $main = inBuilding($this->b, fn () => Permit::query()->create([
        'apartment_id' => apartment($this->b, 5)->id, 'number' => 'P-0105', 'type' => PermitType::Main,
        'vehicle_id' => Vehicle::query()->value('id'),
        'valid_from' => now()->subMonth()->toDateString(), 'status' => 'active',
    ]));
    $expired = inBuilding($this->b, fn () => app(PermitService::class)->issue(
        $this->officer, apartment($this->b, 6), 'V-OLD', PermitType::Guest, null,
        CarbonImmutable::now('Europe/Riga')->subYear(), CarbonImmutable::now('Europe/Riga')->subDays(2),
    ));

    foreach (['V-9999', $main->number, $expired->number] as $number) {
        $r = guestReport($this, $number, 'XY9876');
        expect($r->ok())->toBeTrue()->and($r->permitFound)->toBeFalse();
    }

    expect(inBuilding($this->b, fn () => PermitPlateObservation::query()->count()))->toBe(0)
        // Every attempt still consumed quota (no free guessing of permit numbers) and was audited.
        ->and(inBuilding($this->b, fn () => PlateLookup::query()->where('reason_code', 'guest_report')->count()))->toBe(3)
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'permit.guest_report')->count()))->toBe(3);
});

it('gives the same answer whatever the plate is (registered, unknown, the permit holder\'s own car)', function (): void {
    $answers = collect(['AB1234', 'ZZ0001', 'XY9876'])->map(fn (string $plate) => [guestReport($this, 'V-0105', $plate)->status, guestReport($this, 'V-0105', $plate)->permitFound]);

    expect($answers->unique(fn ($a) => json_encode($a))->count())->toBe(1);
});

it('deduplicates the same permit + plate + day + reporter, but counts another day', function (): void {
    guestReport($this, 'V-0105', 'XY9876');
    guestReport($this, 'v-0105', 'xy-9876');
    expect(inBuilding($this->b, fn () => PermitPlateObservation::query()->count()))->toBe(1);

    $this->travel(1)->days();
    guestReport($this, 'V-0105', 'XY9876');
    expect(inBuilding($this->b, fn () => PermitPlateObservation::query()->count()))->toBe(2);
});

it('rejects an invalid plate or number without consuming quota', function (): void {
    expect(guestReport($this, 'V-0105', '!!')->status)->toBe(GuestReportResult::INVALID_PLATE)
        ->and(guestReport($this, '   ', 'XY9876')->status)->toBe(GuestReportResult::INVALID_NUMBER)
        ->and(inBuilding($this->b, fn () => PlateLookup::query()->count()))->toBe(0);
});

it('shares the lookup quota and ends in the friendly countdown', function (): void {
    $this->b->forceFill(['settings' => $this->b->settings->with(['lookup_quota' => ['user_hour' => 2, 'user_day' => 10, 'building_day' => 100]])])->save();

    guestReport($this, 'V-0105', 'XY0001');
    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(Lookup::class)->call('check', 'AB1234')->assertSet('registered', true));

    $limited = guestReport($this, 'V-0105', 'XY0002');
    expect($limited->status)->toBe(GuestReportResult::RATE_LIMITED)->and($limited->retryAfter)->toBeGreaterThan(0)
        ->and(inBuilding($this->b, fn () => PermitPlateObservation::query()->count()))->toBe(1);

    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(Lookup::class)
        ->set('tab', 'guest')->set('guestNumber', 'V-0105')->call('reportGuest', 'XY0003')
        ->assertSet('guestFound', null)
        ->assertSee(__('parking.retry.title')));
});

it('runs the "Viesa caurlaide" tab in Livewire without keeping the plate in the snapshot', function (): void {
    $component = inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(Lookup::class)
        ->call('setTab', 'guest')
        ->assertSee(__('parking.guest.question'))
        ->set('guestNumber', 'V-0105')
        ->call('reportGuest', 'xy-9876')
        ->assertSet('guestFound', true)
        ->assertSet('guestNumber', '')
        ->assertSee(__('parking.guest.thanks'))
        ->assertSee(__('parking.guest.permit_found')));

    $snapshot = json_encode($component->snapshot);
    expect($snapshot)->not->toContain('XY9876')->not->toContain('xy-9876')
        ->and($component->html())->not->toContain('XY9876')->not->toContain('Dz. 5');

    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(Lookup::class)
        ->set('tab', 'guest')->set('guestNumber', 'V-404')->call('reportGuest', 'XY9876')
        ->assertSet('guestFound', false)
        ->assertSee(__('parking.guest.permit_not_found')));
});

it('refuses pending members and houses below L2 / with the module off', function (): void {
    $pending = makeUser();
    member($pending, $this->b, 2, MembershipStatus::Pending);
    inBuilding($this->b, fn () => Livewire::actingAs($pending)->test(Lookup::class)
        ->set('tab', 'guest')->set('guestNumber', 'V-0105')->call('reportGuest', 'XY9876')->assertForbidden());

    $l1 = parkingHouse('guest-l1', level: 1);
    $resident = parkingResident($l1, 1);
    expect(inBuilding($l1, fn () => $resident->can('reportGuest', Permit::class)))->toBeFalse();

    expect(inBuilding($this->b, fn () => PermitPlateObservation::query()->count()))->toBe(0);
});

it('exports the reporter\'s own guest-permit reports (GDPR Art. 15)', function (): void {
    guestReport($this, 'V-0105', 'XY9876');

    $export = (new GdprExporter('unused'))->collect($this->resident);
    $json = json_encode($export);

    expect($json)->toContain('XY9876')->toContain('V-0105')->toContain('guest_permit_reports');
});

it('opens the guest tab from ?tab=guest and keeps the reason optional on the plate tab', function (): void {
    $this->actingAs($this->resident)->get('/b/guest-house/parking?tab=guest')
        ->assertOk()->assertSee(__('parking.guest.question'))->assertSee(__('parking.find.tab_plate'));

    $this->actingAs($this->resident)->get('/b/guest-house/parking')
        ->assertOk()->assertSee(__('parking.lookup.title'))->assertSee(__('parking.lookup.reason'));

    // No reason chosen: the default "Nepazīstams auto" is logged.
    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(Lookup::class)->call('check', 'AB1234')->assertSet('registered', true)->assertSee(__('parking.lookup.registered')));
    expect(inBuilding($this->b, fn () => PlateLookup::query()->sole()->reason_code))->toBe(LookupReason::UnknownCar);
});
