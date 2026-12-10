<?php

declare(strict_types=1);

use App\Casts\Bytea;
use App\Enums\ParkingReportCategory;
use App\Gdpr\AccountEraser;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Services\Parking\ProblemReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DbRoles;

/*
 * Round 5 retention (SECURITY.md table): report photos deleted on day 90 (file gone, path cleared), report rows after
 * 12 months, guest passes 90 days after they ended — all as majas_retention. Account erasure removes the person's
 * "+1"s, the photos they took, the reporter link of rows they opened and the passes they issued.
 */
it('prunes report photos after 90 days, reports after 12 months and passes 90 days after the end', function (): void {
    Storage::fake('local');
    $owner = DbRoles::connect('majas_owner');
    [$buildingId, $apts] = retentionBuilding($owner, 'retention-neighbours');

    $report = fn (string $createdAt, ?string $photo, string $day) => [
        'id' => strtolower((string) Str::ulid()), 'building_id' => $buildingId,
        'plate_ciphertext' => Bytea::literal(random_bytes(40)), 'plate_bidx' => Bytea::literal(random_bytes(32)), 'plate_key_version' => 1,
        'category' => 'no_permit', 'report_day' => $day, 'status' => 'new', 'registered' => false,
        'photo_path' => $photo, 'photo_bytes' => $photo ? 10 : null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
    ];
    $pass = fn (string $start, int $hours, ?string $endedAt = null) => [
        'id' => strtolower((string) Str::ulid()), 'building_id' => $buildingId, 'apartment_id' => $apts[1],
        'plate_ciphertext' => Bytea::literal(random_bytes(40)), 'plate_bidx' => Bytea::literal(random_bytes(32)), 'plate_key_version' => 1,
        'hours' => $hours, 'starts_at' => $start, 'ends_at' => CarbonImmutable::parse($start)->addHours($hours)->toIso8601String(),
        'ended_at' => $endedAt, 'created_at' => $start,
    ];

    try {
        $oldPhoto = $report(now()->subDays(91)->toIso8601String(), "building/{$buildingId}/parking-reports/old.jpg", now()->subDays(91)->toDateString());
        $newPhoto = $report(now()->subDays(10)->toIso8601String(), "building/{$buildingId}/parking-reports/new.jpg", now()->subDays(10)->toDateString());
        $ancient = $report(now()->subMonths(13)->toIso8601String(), null, now()->subMonths(13)->toDateString());
        foreach ([$oldPhoto, $newPhoto, $ancient] as $r) {
            $owner->table('parking_reports')->insert($r);
        }
        Storage::disk('local')->put($oldPhoto['photo_path'], 'jpeg');
        Storage::disk('local')->put($newPhoto['photo_path'], 'jpeg');

        $oldPass = $pass(now()->subDays(95)->toIso8601String(), 4);
        $endedEarly = $pass(now()->subDays(92)->toIso8601String(), 48, now()->subDays(92)->addHour()->toIso8601String());
        $recent = $pass(now()->subDays(30)->toIso8601String(), 48);
        foreach ([$oldPass, $endedEarly, $recent] as $p) {
            $owner->table('guest_passes')->insert($p);
        }

        config(['database.connections.pgsql_retention.database' => config('database.connections.pgsql.database')]);
        DB::purge('pgsql_retention');

        $this->artisan('prune:parking-reports')->assertSuccessful();
        $this->artisan('prune:guest-passes')->assertSuccessful();

        Storage::disk('local')->assertMissing($oldPhoto['photo_path']);
        Storage::disk('local')->assertExists($newPhoto['photo_path']);
        $old = $owner->table('parking_reports')->where('id', $oldPhoto['id'])->first();
        expect($old->photo_path)->toBeNull()->and($old->photo_deleted_at)->not->toBeNull()
            ->and($owner->table('parking_reports')->where('id', $ancient['id'])->exists())->toBeFalse()
            ->and($owner->table('parking_reports')->where('id', $newPhoto['id'])->value('photo_path'))->toBe($newPhoto['photo_path'])
            ->and($owner->table('guest_passes')->where('building_id', $buildingId)->pluck('id')->all())->toBe([$recent['id']]);
    } finally {
        $owner->table('guest_passes')->where('building_id', $buildingId)->delete();
        $owner->table('parking_reports')->where('building_id', $buildingId)->delete();
        cleanupRetentionBuilding($owner, $buildingId);
    }
});

it('erases the person\'s reports, photos and reporter links with the account', function (): void {
    Storage::fake('local');
    $b = neighbourFeatures(parkingHouse('erase-house'), ['problem_reports']);
    $resident = parkingResident($b, 1);
    $other = parkingResident($b, 2);
    $dir = sys_get_temp_dir().'/mp-r5e-'.uniqid();
    @mkdir($dir);

    inBuilding($b, fn () => app(ProblemReportService::class)->submit($resident, apartment($b, 1), 'XY9876', ParkingReportCategory::NoPermit, 'Pie vārtiem', neighbourJpeg($dir.'/a.jpg')));
    inBuilding($b, fn () => app(ProblemReportService::class)->submit($other, apartment($b, 2), 'XY9876', ParkingReportCategory::NoPermit));
    $report = inBuilding($b, fn () => ParkingReport::query()->sole());
    $path = $report->photo_path;
    Storage::disk('local')->assertExists($path);

    app(AccountEraser::class)->erase($resident);

    $report = inBuilding($b, fn () => ParkingReport::query()->sole());
    expect($report->reporter_user_id)->toBeNull()->and($report->place)->toBeNull()
        ->and($report->photo_path)->toBeNull()->and($report->photo_deleted_at)->not->toBeNull()
        ->and(inBuilding($b, fn () => ParkingReportReporter::query()->pluck('user_id')->map(fn ($id): int => (int) $id)->all()))->toBe([(int) $other->id]);
    Storage::disk('local')->assertMissing($path);
});
