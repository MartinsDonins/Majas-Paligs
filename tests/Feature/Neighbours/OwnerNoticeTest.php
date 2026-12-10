<?php

declare(strict_types=1);

use App\Enums\LookupReason;
use App\Enums\MembershipStatus;
use App\Enums\ParkingReportCategory;
use App\Gdpr\GdprExporter;
use App\Livewire\Parking\MyPermits;
use App\Livewire\Parking\NotifyOwner;
use App\Models\AuditEntry;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Models\PlateLookup;
use App\Notifications\ResidentNotice;
use App\Services\Parking\OwnerNoticeService;
use App\Services\Parking\ParkingReportResult;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * PARK-020 "Paziņot auto īpašniekam": the resident learns only "sent" / "not registered here" (the same yes / no as
 * "Atrodi caurlaidi": logged with the shown result, one shared quota unit). The approved members of the car's
 * apartment get the reason, time and house — never who sent it and never the note. Cooldown per car + reason, a daily
 * cap per car, per-reporter limits, audited, and recorded in the report queue. Synthetic plates only.
 */
beforeEach(function (): void {
    Notification::fake();
    $this->b = neighbourFeatures(parkingHouse('notice-house'), ['owner_notice']);
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    permittedVehicle($this->b, 5, 'AB1234', $this->officer);
    $this->owner = parkingResident($this->b, 5);
    $this->partner = parkingResident($this->b, 5);
    $this->reporter = parkingResident($this->b, 1);
});

function ownerNotice($test, string $plate, ParkingReportCategory $reason = ParkingReportCategory::Lights, ?string $note = null, $who = null): ParkingReportResult
{
    $who ??= $test->reporter;

    return inBuilding($test->b, fn () => app(OwnerNoticeService::class)->notify($who, apartment($test->b, 1), $plate, $reason, $note));
}

it('tells the approved members of the car\'s apartment the reason, time and house — never the reporter', function (): void {
    $pending = makeUser();
    member($pending, $this->b, 5, MembershipStatus::Pending);

    $r = ownerNotice($this, 'ab 1234', ParkingReportCategory::Lights, 'Kreisais lukturis');

    expect($r->status)->toBe(ParkingReportResult::SENT);
    Notification::assertSentTo([$this->owner, $this->partner], ResidentNotice::class, function (ResidentNotice $n, array $channels, $notifiable): bool {
        $data = $n->toArray($notifiable);
        $text = json_encode($data, JSON_UNESCAPED_UNICODE);

        return str_contains($text, ParkingReportCategory::Lights->label('lv'))
            && str_contains($text, $this->b->name)
            && ! str_contains($text, 'Kreisais')            // the note is staff-only
            && ! str_contains($text, $this->reporter->email)
            && ! str_contains($text, 'AB1234')
            && in_array('database', $channels, true) && in_array('mail', $channels, true);
    });
    Notification::assertNotSentTo([$pending, $this->reporter], ResidentNotice::class);

    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());
    expect($report->category)->toBe(ParkingReportCategory::Lights)
        ->and($report->owner_notices)->toBe(1)
        ->and($report->registered)->toBeTrue()
        ->and($report->note)->toBe('Kreisais lukturis');

    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.owner_notice')->sole());
    expect($audit->data['sent'])->toBeTrue()->and($audit->data['recipients'])->toBe(2)
        ->and(json_encode($audit->data))->not->toContain('AB1234');
});

it('answers "not registered" for an unknown car, sends nothing and still logs the shown result', function (): void {
    $r = ownerNotice($this, 'XY9876');

    expect($r->status)->toBe(ParkingReportResult::NOT_REGISTERED);
    Notification::assertNothingSent();

    $log = inBuilding($this->b, fn () => PlateLookup::query()->sole());
    expect($log->reason_code)->toBe(LookupReason::OwnerNotice)->and($log->result)->toBeFalse();
    expect(inBuilding($this->b, fn () => ParkingReport::query()->sole()->registered))->toBeFalse();
});

it('counts a repeat inside the cooldown as "+1" and sends nothing new, but answers the same "sent"', function (): void {
    $other = parkingResident($this->b, 2);

    expect(ownerNotice($this, 'AB1234')->status)->toBe(ParkingReportResult::SENT);
    $second = inBuilding($this->b, fn () => app(OwnerNoticeService::class)->notify($other, apartment($this->b, 2), 'AB1234', ParkingReportCategory::Lights));
    expect($second->status)->toBe(ParkingReportResult::SENT)->and($second->repeat)->toBeTrue();

    Notification::assertSentToTimes($this->owner, ResidentNotice::class, 1);
    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());
    expect($report->reports_count)->toBe(2)->and($report->owner_notices)->toBe(1);

    // After the cooldown the same reason reaches the owner again.
    $this->travel(31)->minutes();
    $third = parkingResident($this->b, 3);
    inBuilding($this->b, fn () => app(OwnerNoticeService::class)->notify($third, apartment($this->b, 3), 'AB1234', ParkingReportCategory::Lights));
    Notification::assertSentToTimes($this->owner, ResidentNotice::class, 2);
});

it('caps notices per car per day across reasons', function (): void {
    config(['majas.parking.owner_notice.plate_day' => 2]);

    foreach ([ParkingReportCategory::Lights, ParkingReportCategory::Alarm, ParkingReportCategory::Window] as $reason) {
        expect(ownerNotice($this, 'AB1234', $reason)->status)->toBe(ParkingReportResult::SENT);
    }

    Notification::assertSentToTimes($this->owner, ResidentNotice::class, 2);
});

it('limits each reporter per hour', function (): void {
    config(['majas.parking.owner_notice.user_hour' => 2]);
    permittedVehicle($this->b, 6, 'CD5678', $this->officer);
    permittedVehicle($this->b, 7, 'EF9012', $this->officer);

    expect(ownerNotice($this, 'AB1234')->status)->toBe(ParkingReportResult::SENT)
        ->and(ownerNotice($this, 'CD5678')->status)->toBe(ParkingReportResult::SENT);

    $third = ownerNotice($this, 'EF9012');
    expect($third->status)->toBe(ParkingReportResult::RATE_LIMITED)->and($third->retryAfter)->toBeGreaterThan(0);
});

it('rejects a note with a phone number or a link and sends nothing', function (): void {
    foreach (['Zvaniet '.syntheticPhone(7), 'skat. https://example.test/x', 'raksti uz kaut.kas@example.test'] as $note) {
        $r = ownerNotice($this, 'AB1234', ParkingReportCategory::Lights, $note);
        expect($r->status)->toBe(ParkingReportResult::INVALID_TEXT);
    }

    Notification::assertNothingSent();
    expect(inBuilding($this->b, fn () => ParkingReport::query()->count()))->toBe(0)
        ->and(inBuilding($this->b, fn () => PlateLookup::query()->count()))->toBe(0);
});

it('refuses non-owner-notice reasons and invalid plates without touching the quota', function (): void {
    expect(ownerNotice($this, 'AB1234', ParkingReportCategory::NoPermit)->status)->toBe(ParkingReportResult::INVALID)
        ->and(ownerNotice($this, '!!')->status)->toBe(ParkingReportResult::INVALID)
        ->and(inBuilding($this->b, fn () => PlateLookup::query()->count()))->toBe(0);
});

it('runs in Livewire without keeping the plate and shows only the neutral answer', function (): void {
    inBuilding($this->b, fn () => Livewire::actingAs($this->reporter)->test(NotifyOwner::class)
        ->call('send', 'AB1234')->assertSet('state', 'no_reason')
        ->call('setReason', 'alarm')->call('send', 'AB1234')
        ->assertSet('state', 'sent')
        ->assertSee(__('neighbours.notify.sent'))
        ->assertDontSee('AB1234')
        ->call('again')->call('setReason', 'blocking')->call('send', 'XY9876')
        ->assertSee(__('neighbours.notify.not_registered')));
});

it('shows the owner a recent-notice card with reason and time only', function (): void {
    ownerNotice($this, 'AB1234', ParkingReportCategory::Window);

    inBuilding($this->b, fn () => Livewire::actingAs($this->owner)->test(MyPermits::class)
        ->assertSee(__('neighbours.notice.recent'))
        ->assertSee(ParkingReportCategory::Window->label())
        ->assertDontSee($this->reporter->email));
});

it('is off by default: 404 page, policy refuses, no link on the lookup page', function (): void {
    $plain = parkingHouse('plain-house');
    $resident = parkingResident($plain, 1);

    expect($plain->settings->parkingFeatures)->toBe(['owner_notice' => false, 'problem_reports' => false, 'guest_passes' => false]);
    $this->actingAs($resident)->get('/b/plain-house/parking/notify')->assertNotFound();
    $this->actingAs($resident)->get('/b/plain-house/parking')->assertOk()->assertDontSee(__('neighbours.tools.notify'));
    expect(inBuilding($plain, fn () => $resident->can('notifyOwner', ParkingReport::class)))->toBeFalse();

    $this->actingAs($this->reporter)->get('/b/notice-house/parking')->assertOk()->assertSee(__('neighbours.tools.notify'));
    $this->actingAs($this->reporter)->get('/b/notice-house/parking/notify')->assertOk();
});

it('refuses pending members and houses below L2 or with the parking module off', function (): void {
    $pending = makeUser();
    member($pending, $this->b, 2, MembershipStatus::Pending);
    expect(inBuilding($this->b, fn () => $pending->can('notifyOwner', ParkingReport::class)))->toBeFalse();

    $l1 = neighbourFeatures(parkingHouse('l1-house', level: 1), ['owner_notice']);
    $resident = parkingResident($l1, 1);
    expect(inBuilding($l1, fn () => $resident->can('notifyOwner', ParkingReport::class)))->toBeFalse();
    $this->actingAs($resident)->get('/b/l1-house/parking/notify')->assertNotFound();
});

it('exports the reporter\'s own notices (GDPR Art. 15) without other reporters', function (): void {
    ownerNotice($this, 'AB1234', ParkingReportCategory::Lights, 'Kreisais lukturis');
    $rows = inBuilding($this->b, fn () => ParkingReportReporter::query()->count());
    expect($rows)->toBe(1);

    $export = (new GdprExporter('unused'))->collect($this->reporter);
    $text = json_encode($export, JSON_UNESCAPED_UNICODE);
    expect($text)->toContain('AB1234')->and($text)->toContain('Kreisais lukturis');

    $ownerExport = json_encode((new GdprExporter('unused'))->collect($this->owner), JSON_UNESCAPED_UNICODE);
    expect($ownerExport)->not->toContain('Kreisais lukturis');
});
