<?php

declare(strict_types=1);

use App\Auth\StepUpService;
use App\Enums\LookupReason;
use App\Enums\MembershipStatus;
use App\Enums\ParkingReportCategory;
use App\Enums\ParkingReportStatus;
use App\Enums\RevealReason;
use App\Filament\Manage\Resources\ParkingReportResource;
use App\Livewire\Parking\ReportProblem;
use App\Models\AuditEntry;
use App\Models\ParkingReport;
use App\Models\PlateLookup;
use App\Services\Parking\ParkingReportResult;
use App\Services\Parking\ParkingReportService;
use App\Services\Parking\ProblemReportService;
use App\Services\Parking\RevealService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * PARK-021 "Ziņot par pārkāpumu" + the officer queue: identical neutral answers (never registered / not registered),
 * the same car + category + day merges into one row ("+1"), rate limits, a re-encoded EXIF-free photo served only
 * through a signed, step-up route, reporter identities only through an audited action, and a manager CSV with no
 * reporters and plates only on rows forwarded to the manager. Synthetic plates only.
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->b = neighbourFeatures(parkingHouse('report-house'), ['problem_reports']);
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    permittedVehicle($this->b, 5, 'AB1234', $this->officer);
    $this->resident = parkingResident($this->b, 1);
    $this->dir = sys_get_temp_dir().'/mp-r5-'.uniqid();
    @mkdir($this->dir);
});

function problemReport($test, string $plate, ParkingReportCategory $category = ParkingReportCategory::NoPermit, ?string $place = null, ?string $photo = null, $who = null, int $apt = 1): ParkingReportResult
{
    $who ??= $test->resident;

    return inBuilding($test->b, fn () => app(ProblemReportService::class)->submit($who, apartment($test->b, $apt), $plate, $category, $place, $photo));
}

it('answers the same neutral "submitted" for registered and unknown cars and logs no result', function (): void {
    $a = problemReport($this, 'AB1234', ParkingReportCategory::Blocking, 'Pie 2. kāpņu telpas');
    $b = problemReport($this, 'XY9876');

    expect($a)->toEqual($b)->and($a->status)->toBe(ParkingReportResult::SUBMITTED);
    $logs = inBuilding($this->b, fn () => PlateLookup::query()->get());
    expect($logs)->toHaveCount(2)
        ->and($logs->every(fn (PlateLookup $l): bool => $l->reason_code === LookupReason::ProblemReport && $l->result === null))->toBeTrue();

    $rows = inBuilding($this->b, fn () => ParkingReport::query()->orderBy('created_at')->get());
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->place)->toBe('Pie 2. kāpņu telpas')
        ->and($rows[0]->status)->toBe(ParkingReportStatus::New)
        ->and((int) $rows[0]->reporter_user_id)->toBe((int) $this->resident->id)
        ->and(collect($rows[0]->getAttributes())->filter(fn ($v): bool => is_string($v) && str_contains($v, 'AB1234'))->all())->toBe([]);
});

it('merges the same car on the same day into one row with "+1" per new reporter, whatever the category', function (): void {
    $other = parkingResident($this->b, 2);

    problemReport($this, 'XY9876');
    problemReport($this, 'xy 9876');                                 // same reporter again: no extra "+1"
    problemReport($this, 'XY9876', who: $other, apt: 2);
    $third = parkingResident($this->b, 3);
    problemReport($this, 'XY9876', ParkingReportCategory::DisabledSpot, who: $third, apt: 3);

    $rows = inBuilding($this->b, fn () => ParkingReport::query()->orderBy('created_at')->get());
    expect($rows)->toHaveCount(1)->and($rows[0]->reports_count)->toBe(3)->and($rows[0]->category)->toBe(ParkingReportCategory::NoPermit);

    // Another day is a new row.
    $this->travel(1)->days();
    problemReport($this, 'XY9876', who: $other, apt: 2);
    expect(inBuilding($this->b, fn () => ParkingReport::query()->count()))->toBe(2);
});

it('limits reports per reporter per day', function (): void {
    config(['majas.parking.reports.user_day' => 2]);

    expect(problemReport($this, 'XY0001')->status)->toBe(ParkingReportResult::SUBMITTED)
        ->and(problemReport($this, 'XY0002')->status)->toBe(ParkingReportResult::SUBMITTED)
        ->and(problemReport($this, 'XY0003')->status)->toBe(ParkingReportResult::LIMIT);
});

it('rejects a place with a phone number or a link and owner-notice-only categories', function (): void {
    expect(problemReport($this, 'XY9876', place: 'zvaniet '.syntheticPhone(3))->status)->toBe(ParkingReportResult::INVALID_TEXT)
        ->and(problemReport($this, 'XY9876', place: 'www.example.test')->status)->toBe(ParkingReportResult::INVALID_TEXT)
        ->and(problemReport($this, 'XY9876', ParkingReportCategory::Lights)->status)->toBe(ParkingReportResult::INVALID)
        ->and(inBuilding($this->b, fn () => ParkingReport::query()->count()))->toBe(0);
});

it('re-encodes the photo without EXIF/GPS and serves it only through the signed step-up route', function (): void {
    problemReport($this, 'XY9876', photo: neighbourJpeg($this->dir.'/in.jpg'));
    $r = inBuilding($this->b, fn () => ParkingReport::query()->sole());

    expect($r->photo_path)->toBe("building/{$this->b->id}/parking-reports/{$r->id}.jpg");
    $stored = Storage::disk('local')->get($r->photo_path);
    expect($stored)->not->toContain('Exif')->not->toContain('GPSLatitude')
        ->and(getimagesizefromstring($stored)['mime'])->toBe('image/jpeg');

    $url = inBuilding($this->b, fn () => ParkingReportService::photoUrl($r));
    $this->actingAs($this->resident)->get($url)->assertForbidden();
    $this->actingAs($this->officer)->get($url)->assertRedirect(); // step-up first
    steppedUp($this->officer);
    $this->actingAs($this->officer)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs($this->officer)->get(str_replace('signature=', 'signature=x', $url))->assertForbidden();
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.photo_view')->count()))->toBe(1);
});

it('runs the page in Livewire: category required, neutral answer, own list with a neutral state', function (): void {
    $jpeg = UploadedFile::fake()->createWithContent('p.jpg', (string) file_get_contents(neighbourJpeg($this->dir.'/ok.jpg', 400, 300)));

    inBuilding($this->b, fn () => Livewire::actingAs($this->resident)->test(ReportProblem::class)
        ->call('submit', 'AB1234')->assertSet('state', 'no_category')
        ->call('setCategory', 'disabled_spot')->set('place', 'Pie vārtiem')->set('photo', $jpeg)
        ->call('submit', 'AB1234')
        ->assertSet('state', ParkingReportResult::SUBMITTED)
        ->assertSee(__('neighbours.report.thanks'))
        ->assertDontSee('AB1234')
        ->call('again')
        ->assertSee(__('neighbours.report.mine'))
        ->assertSee(ParkingReportCategory::DisabledSpot->label())
        ->assertSee(__('neighbours.report.state.submitted')));

    expect(inBuilding($this->b, fn () => ParkingReport::query()->sole()->hasPhoto()))->toBeTrue();
});

it('lets only staff see the queue; reporters only through an audited action naming them as subjects', function (): void {
    problemReport($this, 'XY9876');
    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());

    expect(inBuilding($this->b, fn () => $this->resident->can('viewAny', ParkingReport::class)))->toBeFalse()
        ->and(inBuilding($this->b, fn () => $this->officer->can('viewAny', ParkingReport::class)))->toBeTrue()
        ->and(inBuilding($this->b, fn () => $this->officer->can('delete', $report)))->toBeFalse();

    $rows = inBuilding($this->b, fn () => app(ParkingReportService::class)->reporters($this->officer, $report));
    expect($rows)->toHaveCount(1)->and((string) $rows[0]['apartment'])->toBe('1');

    $audit = inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.reporters')->sole());
    expect($audit->subject_user_ids)->toBe([(int) $this->resident->id]);
});

it('opens the Filament queue for the officer and changes the status (audited)', function (): void {
    problemReport($this, 'XY9876');
    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());

    $this->actingAs($this->officer);
    app(StepUpService::class)->markFresh($this->officer, 'totp');
    $this->get('/admin/b/report-house/parking-reports')->assertOk()->assertSee($report->groupRef())->assertDontSee('XY9876');
    $this->actingAs($this->resident);
    app(StepUpService::class)->markFresh($this->resident, 'email');
    expect($this->get('/admin/b/report-house/parking-reports')->status())->toBeIn([302, 403]);
    expect(inBuilding($this->b, fn () => ParkingReportResource::canViewAny()))->toBeFalse();

    inBuilding($this->b, fn () => app(ParkingReportService::class)->setStatus($this->officer, $report, ParkingReportStatus::Forwarded));
    expect($report->refresh()->status)->toBe(ParkingReportStatus::Forwarded)
        ->and((int) $report->handled_by)->toBe((int) $this->officer->id)
        ->and($report->reporterState())->toBe('handled')
        ->and(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.status')->count()))->toBe(1);
});

it('reveals a reported plate only with a fresh step-up, a reason and the shared cap', function (): void {
    problemReport($this, 'AB1234', ParkingReportCategory::Blocking);
    $report = inBuilding($this->b, fn () => ParkingReport::query()->sole());

    expect(inBuilding($this->b, fn () => $this->officer->can('reveal', $report)))->toBeFalse();
    steppedUp($this->officer);
    expect(inBuilding($this->b, fn () => $this->officer->can('reveal', $report)))->toBeTrue();

    $this->actingAs($this->officer);
    $r = inBuilding($this->b, fn () => app(RevealService::class)->revealReport($this->officer, $report, RevealReason::BlockingExit));
    expect($r)->toBe(['plate' => 'AB1234', 'registered' => true]);
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.reveal')->sole())->reason_code)->toBe(RevealReason::BlockingExit->value);
});

it('downloads the manager CSV via a signed step-up URL: no reporters, plates only on forwarded rows', function (): void {
    problemReport($this, 'AB1234', ParkingReportCategory::Blocking, 'Pie vārtiem');
    problemReport($this, 'XY9876', ParkingReportCategory::NoPermit);
    $forward = inBuilding($this->b, fn () => ParkingReport::query()->where('category', 'blocking')->sole());
    inBuilding($this->b, fn () => app(ParkingReportService::class)->setStatus($this->officer, $forward, ParkingReportStatus::Forwarded));

    $this->actingAs($this->officer);
    $url = inBuilding($this->b, fn () => ParkingReportService::exportUrl());
    $this->get($url)->assertRedirect();
    steppedUp($this->officer);
    $csv = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

    expect($csv)->toContain('AB1234')->not->toContain('XY9876')
        ->toContain('Pie vārtiem')
        ->not->toContain($this->resident->email)
        ->toContain(ParkingReportStatus::Forwarded->label());
    expect(Storage::disk('local')->allFiles())->toBe([]);
    expect(inBuilding($this->b, fn () => AuditEntry::query()->where('action', 'parking_report.export')->sole())->data)
        ->toMatchArray(['rows' => 2, 'plates' => 1]);

    $this->actingAs($this->resident)->get($url)->assertForbidden();

    config(['majas.parking.reports.export_per_day' => 1]);
    $this->actingAs($this->officer)->get($url)->assertStatus(429);
});

it('is off by default and refuses pending members', function (): void {
    $plain = parkingHouse('plain-house');
    $resident = parkingResident($plain, 1);
    $this->actingAs($resident)->get('/b/plain-house/parking/report')->assertNotFound();

    $pending = makeUser();
    member($pending, $this->b, 2, MembershipStatus::Pending);
    expect(inBuilding($this->b, fn () => $pending->can('create', ParkingReport::class)))->toBeFalse();
    $this->actingAs($this->resident)->get('/b/report-house/parking/report')->assertOk();
});
