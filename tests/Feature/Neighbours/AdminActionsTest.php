<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\ParkingReportCategory;
use App\Enums\ParkingReportStatus;
use App\Enums\RevealReason;
use App\Filament\Manage\Resources\GuestPassResource\Pages\ListGuestPasses;
use App\Filament\Manage\Resources\ParkingReportResource\Pages\ListParkingReports;
use App\Models\AuditEntry;
use App\Models\GuestPass;
use App\Models\ParkingReport;
use App\Services\Parking\GuestPassService;
use App\Services\Parking\OwnerNoticeService;
use App\Services\Parking\ProblemReportService;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Symfony\Component\Mailer\Transport\TransportInterface;

/*
 * Round 5 staff actions executed through Filament (not only rendered): status, note, reporters, reveal with and
 * without a fresh step-up, the manager CSV header action, guest pass reveal / end — plus one owner notice delivered
 * for real (unfaked mail + database channels). Synthetic plates only.
 */
beforeEach(function (): void {
    $this->b = neighbourFeatures(parkingHouse('actions-house'), ['owner_notice', 'problem_reports', 'guest_passes']);
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    permittedVehicle($this->b, 5, 'AB1234', $this->officer);
    $this->owner = parkingResident($this->b, 5);
    $this->resident = parkingResident($this->b, 1);

    inBuilding($this->b, fn () => app(ProblemReportService::class)->submit($this->resident, apartment($this->b, 1), 'AB1234', ParkingReportCategory::Blocking, 'Pie vārtiem'));
    $this->report = inBuilding($this->b, fn () => ParkingReport::query()->sole());
    inBuilding($this->b, fn () => $this->report->forceFill(['note' => 'Durvis ciet'])->save());

    $this->actingAs($this->officer);
    Filament::setCurrentPanel(Filament::getPanel('manage'));
    Filament::setTenant($this->b);
});

it('runs status, note, reporters and the export action from the queue', function (): void {
    app(StepUpService::class)->markFresh($this->officer, 'totp');

    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListParkingReports::class)
        ->assertCanSeeTableRecords([$this->report])
        ->callTableAction('setStatus', $this->report, data: ['status' => ParkingReportStatus::WarningPlaced->value])
        ->assertHasNoTableActionErrors()
        ->mountTableAction('note', $this->report)
        ->assertMountedActionModalSee('Durvis ciet'));
    expect($this->report->refresh()->status)->toBe(ParkingReportStatus::WarningPlaced);

    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListParkingReports::class)
        ->callTableAction('reporters', $this->report)
        ->assertNotified(__('neighbours.admin.report.reporters')));
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.reporters')->count()))->toBe(1);

    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListParkingReports::class)
        ->callAction('export')
        ->assertRedirect());
});

it('reveals from the queue only with a fresh step-up', function (): void {
    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListParkingReports::class)
        ->callTableAction('reveal', $this->report, data: ['reason' => RevealReason::BlockingExit->value])
        ->assertNotified(__('admin.parking.reveal.step_up')));
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.reveal')->count()))->toBe(0);

    app(StepUpService::class)->markFresh($this->officer, 'totp');
    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListParkingReports::class)
        ->callTableAction('reveal', $this->report, data: ['reason' => RevealReason::BlockingExit->value])
        ->assertNotified(__('neighbours.admin.report.revealed', ['plate' => 'AB1234'])));
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.reveal')->count()))->toBe(1);
});

it('reveals and ends a guest pass from the staff list', function (): void {
    $host = parkingResident($this->b, 4);
    $pass = inBuilding($this->b, fn () => app(GuestPassService::class)->issue($host, apartment($this->b, 4), 'GH4321', 4)['pass']);

    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListGuestPasses::class)
        ->callTableAction('reveal', $pass, data: ['reason' => RevealReason::Damage->value])
        ->assertNotified(__('admin.parking.reveal.step_up')));

    app(StepUpService::class)->markFresh($this->officer, 'totp');
    inBuilding($this->b, fn () => Livewire::actingAs($this->officer)->test(ListGuestPasses::class)
        ->assertCanSeeTableRecords([$pass])
        ->callTableAction('reveal', $pass, data: ['reason' => RevealReason::Damage->value])
        ->assertNotified(__('neighbours.admin.pass.revealed', ['plate' => 'GH4321']))
        ->callTableAction('end', $pass));

    expect(inBuilding($this->b, fn () => GuestPass::query()->sole()->ended_at))->not->toBeNull()
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'guest_pass.end')->sole()->actor_role))->not->toBe('resident');
});

it('delivers an owner notice for real by e-mail and in-app', function (): void {
    $before = iterator_count((function () {
        /** @var TransportInterface $t */
        $t = app('mailer')->getSymfonyTransport();

        return $t->messages();
    })());

    inBuilding($this->b, fn () => app(OwnerNoticeService::class)->notify($this->resident, apartment($this->b, 1), 'AB1234', ParkingReportCategory::Lights));

    $messages = array_map(static fn ($m) => $m->getOriginalMessage(), iterator_to_array(app('mailer')->getSymfonyTransport()->messages()));
    $mails = array_slice($messages, $before);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->getTo()[0]->getAddress())->toBe($this->owner->email)
        ->and((string) $mails[0]->getTextBody())->toContain(ParkingReportCategory::Lights->label('lv'))
        ->not->toContain($this->resident->email)
        ->not->toContain('AB1234');

    expect($this->owner->notifications()->count())->toBe(1)
        ->and(json_encode($this->owner->notifications()->first()->data, JSON_UNESCAPED_UNICODE))->toContain(ParkingReportCategory::Lights->label('lv'));
});
