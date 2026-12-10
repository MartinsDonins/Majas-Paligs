<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Casts\Bytea;
use App\Enums\LookupReason;
use App\Enums\MembershipRole;
use App\Enums\ParkingReportCategory;
use App\Enums\RevealReason;
use App\Gdpr\AccountEraser;
use App\Gdpr\GdprExporter;
use App\Livewire\Parking\GuestPasses;
use App\Livewire\Parking\Lookup;
use App\Models\AuditEntry;
use App\Models\GuestPass;
use App\Models\ParkingReport;
use App\Models\PlateLookup;
use App\Models\Vehicle;
use App\Services\Parking\GuestPassService;
use App\Services\Parking\GuestPermitAnalytics;
use App\Services\Parking\ParkingReportService;
use App\Services\Parking\PlateLookupService;
use App\Services\Parking\ProblemReportService;
use App\Services\Parking\RevealService;
use Livewire\Livewire;

/*
 * PARK-022 digital guest pass: one plate for 2 / 4 / 12 / 24 / 48 h within the house limits (per apartment per month,
 * N active), sealed with PlateVault + blind index; "Atrodi caurlaidi" answers "Ir viesa caurlaide (līdz HH:MM)" without
 * the apartment; officers list passes as refs and reveal through RevealService; analytics count pass days with a
 * source label; re-key, GDPR export and erasure cover it. Synthetic plates only.
 */
beforeEach(function (): void {
    $this->b = neighbourFeatures(parkingHouse('pass-house'), ['guest_passes'], ['guest_pass_month' => 3, 'guest_pass_active' => 2]);
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    $this->host = parkingResident($this->b, 4);
    $this->neighbour = parkingResident($this->b, 1);
});

/**
 * @return array{status: string, pass: ?GuestPass}
 */
function issuePass($test, string $plate, int $hours = 4, $who = null, int $apt = 4): array
{
    $who ??= $test->host;

    return inBuilding($test->b, fn () => app(GuestPassService::class)->issue($who, apartment($test->b, $apt), $plate, $hours));
}

it('issues a sealed pass and the lookup answers "guest pass until HH:MM" without the apartment', function (): void {
    $r = issuePass($this, 'gh 4321', 12);

    expect($r['status'])->toBe(GuestPassService::ISSUED);
    $pass = $r['pass'];
    expect($pass->hours)->toBe(12)
        ->and(collect($pass->getAttributes())->filter(fn ($v): bool => is_string($v) && str_contains($v, 'GH4321'))->all())->toBe([])
        ->and(inBuilding($this->b, fn () => app(GuestPassService::class)->plateOf($pass)))->toBe('GH4321');

    $res = inBuilding($this->b, fn () => app(PlateLookupService::class)->lookup($this->neighbour, 'GH4321', LookupReason::UnknownCar));
    expect($res->registered)->toBeFalse()
        ->and($res->guestUntil?->timezone('Europe/Riga')->format('H:i'))->toBe($pass->ends_at->timezone('Europe/Riga')->format('H:i'));
    expect(inBuilding($this->b, fn () => PlateLookup::query()->latest('id')->first()->result))->toBeTrue();

    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(Lookup::class)->call('check', 'GH4321')
        ->assertSee(__('neighbours.lookup.guest_pass', ['time' => $pass->ends_at->timezone('Europe/Riga')->format('H:i')]))
        ->assertDontSee(__('admin.apartment.short', ['n' => 4])));
});

it('answers "no permit" once the pass ended early or ran out, and when the feature is off', function (): void {
    $pass = issuePass($this, 'GH4321', 2)['pass'];
    inBuilding($this->b, fn () => app(GuestPassService::class)->end($this->host, $pass));
    expect(inBuilding($this->b, fn () => app(PlateLookupService::class)->lookup($this->neighbour, 'GH4321', LookupReason::UnknownCar)->guestUntil))->toBeNull();

    issuePass($this, 'JK1111', 2);
    $this->travel(3)->hours();
    expect(inBuilding($this->b, fn () => app(PlateLookupService::class)->lookup($this->neighbour, 'JK1111', LookupReason::UnknownCar)->guestUntil))->toBeNull();

    $this->travel(-3)->hours();
    neighbourFeatures($this->b, []);
    expect(inBuilding($this->b->refresh(), fn () => app(PlateLookupService::class)->lookup($this->neighbour, 'JK1111', LookupReason::UnknownCar)->guestUntil))->toBeNull();
});

it('enforces the active and monthly limits and the allowed durations', function (): void {
    expect(issuePass($this, 'AA0001', 3)['status'])->toBe(GuestPassService::INVALID_HOURS)
        ->and(issuePass($this, '!!')['status'])->toBe(GuestPassService::INVALID)
        ->and(issuePass($this, 'AA0001')['status'])->toBe(GuestPassService::ISSUED)
        ->and(issuePass($this, 'AA0002')['status'])->toBe(GuestPassService::ISSUED)
        ->and(issuePass($this, 'AA0003')['status'])->toBe(GuestPassService::LIMIT_ACTIVE);

    $first = inBuilding($this->b, fn () => GuestPass::query()->orderBy('starts_at')->first());
    inBuilding($this->b, fn () => app(GuestPassService::class)->end($this->host, $first));
    expect(issuePass($this, 'AA0003')['status'])->toBe(GuestPassService::ISSUED);

    inBuilding($this->b, fn () => GuestPass::query()->get()->each(fn (GuestPass $p) => app(GuestPassService::class)->end($this->host, $p)));
    expect(issuePass($this, 'AA0004')['status'])->toBe(GuestPassService::LIMIT_MONTH);
});

it('lets only members who manage the apartment\'s cars issue and end passes', function (): void {
    $tenant = parkingResident($this->b, 4, MembershipRole::Tenant);
    $canTenant = inBuilding($this->b, fn () => $tenant->can('create', [GuestPass::class, (int) apartment($this->b, 4)->id]));
    $canHost = inBuilding($this->b, fn () => $this->host->can('create', [GuestPass::class, (int) apartment($this->b, 4)->id]));
    $canNeighbour = inBuilding($this->b, fn () => $this->neighbour->can('create', [GuestPass::class, (int) apartment($this->b, 4)->id]));
    expect($canHost)->toBeTrue()->and($canNeighbour)->toBeFalse()
        ->and($canTenant)->toBe(inBuilding($this->b, fn () => $tenant->can('declare', [Vehicle::class, apartment($this->b, 4)])));

    $pass = issuePass($this, 'GH4321')['pass'];
    expect(inBuilding($this->b, fn () => $this->neighbour->can('end', $pass)))->toBeFalse()
        ->and(inBuilding($this->b, fn () => $this->officer->can('end', $pass)))->toBeTrue();
});

it('runs the page in Livewire: own passes with the plate, end early, usage counter', function (): void {
    inBuilding($this->b, fn () => Livewire::actingAs($this->host)->test(GuestPasses::class)
        ->call('setHours', 24)->call('issue', 'GH4321')
        ->assertSet('state', GuestPassService::ISSUED)
        ->assertSee(__('neighbours.pass.issued'))
        ->assertSee('GH4321')
        ->assertSee(__('neighbours.pass.usage', ['used' => 1, 'month' => 3, 'active' => 1, 'max' => 2])));

    $pass = inBuilding($this->b, fn () => GuestPass::query()->sole());
    expect($pass->hours)->toBe(24);

    inBuilding($this->b, fn () => Livewire::actingAs($this->host)->test(GuestPasses::class)
        ->call('endPass', $pass->id)->assertSet('state', 'ended'));
    expect($pass->refresh()->ended_at)->not->toBeNull();

    inBuilding($this->b, fn () => Livewire::actingAs($this->neighbour)->test(GuestPasses::class)
        ->call('endPass', $pass->id)->assertForbidden());
});

it('is off by default (404) and counts in the guest analytics as pass days with a source label', function (): void {
    $plain = parkingHouse('plain-house');
    $this->actingAs(parkingResident($plain, 1))->get('/b/plain-house/parking/guest-passes')->assertNotFound();
    $this->actingAs($this->host)->get('/b/pass-house/parking/guest-passes')->assertOk();

    issuePass($this, 'GH4321', 48);
    $this->travel(30)->hours();                                 // pass days count only up to today
    $rows = inBuilding($this->b, fn () => app(GuestPermitAnalytics::class)->byPlate());
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['pass_days'])->toBeGreaterThanOrEqual(2)
        ->and($rows[0]['observations'])->toBe(0);

    $bidx = inBuilding($this->b, fn () => app(GuestPermitAnalytics::class)->bidxForRef($rows[0]['ref']));
    expect($bidx)->toBe(Bytea::decode(inBuilding($this->b, fn () => GuestPass::query()->value('plate_bidx'))));
});

it('lists passes for staff as refs and reveals a plate only with step-up, reason and audit', function (): void {
    $pass = issuePass($this, 'GH4321')['pass'];

    $this->actingAs($this->officer);
    app(StepUpService::class)->markFresh($this->officer, 'totp');
    $this->get('/admin/b/pass-house/guest-passes')->assertOk()
        ->assertSee(GuestPermitAnalytics::ref((int) $this->b->id, (string) Bytea::decode($pass->plate_bidx)))
        ->assertDontSee('GH4321');
    $this->actingAs($this->host)->get('/admin/b/pass-house/guest-passes')->assertForbidden();

    $this->travel(3)->hours();                                  // step-up is no longer fresh
    expect(inBuilding($this->b, fn () => $this->officer->can('reveal', $pass)))->toBeFalse();
    steppedUp($this->officer);
    $this->actingAs($this->officer);
    $plate = inBuilding($this->b, fn () => app(RevealService::class)->revealGuestPass($this->officer, $pass, RevealReason::BlockingExit));
    expect($plate)->toBe('GH4321');

    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'guest_pass.reveal')->sole());
    expect($audit->subject_user_ids)->toBe([(int) $this->host->id]);
});

it('survives a re-key of the house plates (guest passes and the report queue)', function (): void {
    $pass = issuePass($this, 'GH4321')['pass'];
    $before = (string) Bytea::decode($pass->plate_bidx);
    inBuilding($this->b, fn () => app(ProblemReportService::class)->submit($this->neighbour, apartment($this->b, 1), 'XY9876', ParkingReportCategory::NoPermit));
    $reportBefore = (string) Bytea::decode(inBuilding($this->b, fn () => ParkingReport::query()->value('plate_bidx')));

    $this->artisan('plates:rekey', ['building' => 'pass-house'])->assertSuccessful();

    $after = inBuilding($this->b, fn () => GuestPass::query()->sole());
    expect($after->plate_key_version)->toBe(2)
        ->and((string) Bytea::decode($after->plate_bidx))->not->toBe($before)
        ->and(inBuilding($this->b, fn () => app(GuestPassService::class)->plateOf($after)))->toBe('GH4321')
        ->and(inBuilding($this->b->refresh(), fn () => app(PlateLookupService::class)->lookup($this->neighbour, 'GH4321', LookupReason::UnknownCar)->guestUntil))->not->toBeNull();

    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());
    expect($report->plate_key_version)->toBe(2)
        ->and((string) Bytea::decode($report->plate_bidx))->not->toBe($reportBefore)
        ->and(inBuilding($this->b, fn () => app(ParkingReportService::class)->plateOf($report)))->toBe('XY9876');
});

it('exports the issuer\'s passes and erases them with the account', function (): void {
    issuePass($this, 'GH4321');

    $json = json_encode((new GdprExporter('unused'))->collect($this->host));
    expect($json)->toContain('guest_passes_issued')->toContain('GH4321');

    app(AccountEraser::class)->erase($this->host);
    expect(inBuilding($this->b, fn () => GuestPass::query()->count()))->toBe(0);
});
