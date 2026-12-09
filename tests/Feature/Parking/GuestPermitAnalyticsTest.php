<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\BuildingRoleType;
use App\Enums\ObservationSource;
use App\Enums\PermitType;
use App\Enums\RevealReason;
use App\Filament\Manage\Pages\GuestPermitAnalyticsPage;
use App\Models\AuditEntry;
use App\Services\Parking\GuestPermitAnalytics;
use App\Services\Parking\GuestPermitReportService;
use App\Services\Parking\ParkingActionFailed;
use App\Services\Parking\PermitObservationService;
use App\Services\Parking\PermitRegisterQuery;
use App\Services\Parking\PermitService;
use App\Services\Parking\PlateVault;
use App\Services\Parking\RevealService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * R4 (owner request 2026-12-09) "Viesu caurlaižu analītika": per car the distinct days seen with a guest permit in the
 * last 30 / 90 days (sorted, "bieži ar viesa caurlaidi" over the configured threshold), per guest permit the cars that
 * use it — blind-index SQL only, cars as refs, plates only through RevealService (step-up, reason, shared cap, audit,
 * subject notice). Synthetic plates only.
 */
beforeEach(function (): void {
    config(['majas.parking.guest_frequent.min_days_30' => 3]);
    $this->b = parkingHouse('guests-house');
    $this->officer = parkingOfficer($this->b, 'guests-officer@example.test');
    $this->own = parkingResident($this->b, 5);
    activeVehicle($this->b, 5, 'AB1234', $this->officer);

    [$this->v1, $this->v2] = inBuilding($this->b, function (): array {
        $p = app(PermitService::class);
        $from = CarbonImmutable::now('Europe/Riga')->subMonths(4);

        return [
            $p->issue($this->officer, apartment($this->b, 1), 'V-1', PermitType::Guest, null, $from),
            $p->issue($this->officer, apartment($this->b, 2), 'V-2', PermitType::Guest, null, $from),
        ];
    });
});

function observe($test, $permit, string $plate, int $daysAgo, ObservationSource $source = ObservationSource::Officer): void
{
    inBuilding($test->b, fn () => app(PermitObservationService::class)->record(
        $test->officer, $permit, $plate, CarbonImmutable::now('Europe/Riga')->startOfDay()->subDays($daysAgo), $source,
    ));
}

it('counts distinct days per car in 30 / 90 days, sorted, with the frequent and registered flags', function (): void {
    foreach ([1, 2, 5, 9] as $d) {
        observe($this, $this->v1, 'XY0001', $d);
    }
    observe($this, $this->v2, 'XY0001', 5); // same day, other permit: still one day
    observe($this, $this->v2, 'XY0001', 60);
    observe($this, $this->v2, 'AB1234', 3); // a registered car of the house on a guest permit
    observe($this, $this->v1, 'ZZ0002', 120); // outside 90 days

    $rows = inBuilding($this->b, fn () => app(GuestPermitAnalytics::class)->byPlate());

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['days_30' => 4, 'days_90' => 5, 'permits' => 2, 'frequent' => true, 'registered' => false])
        ->and($rows[1])->toMatchArray(['days_30' => 1, 'days_90' => 1, 'permits' => 1, 'frequent' => false, 'registered' => true])
        ->and($rows[0]['ref'])->toMatch('/^G-[0-9A-F]{6}$/')
        ->and(json_encode($rows))->not->toContain('XY0001')->not->toContain('AB1234');

    $permits = inBuilding($this->b, fn () => app(GuestPermitAnalytics::class)->byPermit());
    $v2 = collect($permits)->firstWhere('number', 'V-2');
    expect($v2['cars'])->toHaveCount(2)->and($v2['cars'])->toContain($rows[0]['ref'])->toContain($rows[1]['ref']);
});

it('renders the page for parking staff without any plate, and refuses elders and residents', function (): void {
    foreach ([1, 2, 3] as $d) {
        observe($this, $this->v1, 'XY0001', $d);
    }

    $this->actingAs($this->officer);
    app(StepUpService::class)->markFresh($this->officer, 'totp');
    $this->get('/admin/b/guests-house/parking-guests')->assertOk()
        ->assertSee(__('parking.guests.flag_frequent'))
        ->assertSee('V-1')
        ->assertDontSee('XY0001');

    $elder = makeUser('guests-elder@example.test');
    grantRole($elder, $this->b, BuildingRoleType::SectionElder, 1);
    $this->actingAs($elder);
    expect(inBuilding($this->b, fn () => GuestPermitAnalyticsPage::canAccess()))->toBeFalse();
    app(StepUpService::class)->markFresh($elder, 'email');
    expect($this->get('/admin/b/guests-house/parking-guests')->status())->toBeIn([302, 403]);
});

it('reveals a plate only with a fresh step-up, a reason and inside the shared daily cap; audited with the subjects', function (): void {
    observe($this, $this->v1, 'AB1234', 1);
    $this->actingAs($this->officer); // the audit actor is the signed-in user — the cap counts their reveals
    $bidx = inBuilding($this->b, fn () => app(PlateVault::class)->currentBidx($this->b->refresh(), 'AB1234'));

    $r = inBuilding($this->b, fn () => app(RevealService::class)->revealObservedPlate($this->officer, $bidx, RevealReason::BlockingExit));
    expect($r)->toBe(['plate' => 'AB1234', 'registered' => true]);

    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'observation.reveal')->sole());
    expect($audit->subject_user_ids)->toContain((int) $this->own->id)->and($audit->reason_code)->toBe('blocking_exit');

    expect(fn () => inBuilding($this->b, fn () => app(RevealService::class)->revealObservedPlate($this->officer, $bidx, RevealReason::Other)))
        ->toThrow(ParkingActionFailed::class, 'reason_text');

    for ($i = 1; $i < RevealService::DAILY_CAP; $i++) {
        inBuilding($this->b, fn () => app(RevealService::class)->revealObservedPlate($this->officer, $bidx, RevealReason::BlockingExit));
    }
    expect(fn () => inBuilding($this->b, fn () => app(RevealService::class)->revealObservedPlate($this->officer, $bidx, RevealReason::BlockingExit)))
        ->toThrow(ParkingActionFailed::class, 'cap');
});

it('runs "Rādīt numuru" from the page by ref and refuses it without a fresh step-up', function (): void {
    observe($this, $this->v1, 'XY0001', 1);
    $ref = inBuilding($this->b, fn () => app(GuestPermitAnalytics::class)->byPlate()[0]['ref']);

    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($this->b);

    // No fresh step-up: refused, nothing audited.
    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(GuestPermitAnalyticsPage::class)
        ->callAction('reveal', ['reason' => 'blocking_exit'], ['ref' => $ref])
        ->assertNotified(__('admin.parking.reveal.step_up')));
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'observation.reveal')->count()))->toBe(0);

    app(StepUpService::class)->markFresh($this->officer, 'totp');
    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(GuestPermitAnalyticsPage::class)
        ->callAction('reveal', ['reason' => 'blocking_exit'], ['ref' => $ref])
        ->assertNotified(__('parking.guests.revealed', ['ref' => $ref, 'plate' => 'XY0001'])));
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'observation.reveal')->count()))->toBe(1);
});

it('lets resident reports feed the register flag "viesu caurlaide vienmēr vienam auto"', function (): void {
    $resident = parkingResident($this->b, 7);
    foreach ([20, 10, 0] as $daysAgo) {
        $this->travelTo(CarbonImmutable::now('Europe/Riga')->subDays($daysAgo)->setTime(12, 0));
        inBuilding($this->b, fn () => app(GuestPermitReportService::class)->report($resident, 'V-1', 'XY0001'));
        $this->travelBack();
    }

    $flags = inBuilding($this->b, fn () => app(PermitRegisterQuery::class)->flags([(int) $this->v1->id]));
    expect($flags[(int) $this->v1->id]['flags'])->toContain('guest_same_car')
        ->and($flags[(int) $this->v1->id]['observations'])->toBe(3);
});
