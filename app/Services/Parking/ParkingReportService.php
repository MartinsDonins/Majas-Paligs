<?php

declare(strict_types=1);

namespace App\Services\Parking;

use App\Audit\AuditLogger;
use App\Casts\Bytea;
use App\Enums\ParkingReportCategory;
use App\Enums\ParkingReportStatus;
use App\Gdpr\CsvWriter;
use App\Models\Apartment;
use App\Models\AuditEntry;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Models\User;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The house's parking report queue (round 5, PARK-020 / PARK-021): one row per car (blind index) + category + day in
 * Riga; a repeat that day is a "+1" (one reporter row per person, a second click by the same person counts nothing).
 * Residents write through OwnerNoticeService / ProblemReportService; parking_officer / building_admin work the queue
 * here — status, photo (5-minute signed URL), "Ziņotāji" (audited, reporters as data subjects) and the manager's CSV
 * (no reporter identities; a plate only for rows the officer marked "nodots pārvaldniekam").
 */
final class ParkingReportService
{
    public const PHOTO_RETENTION_DAYS = 90;

    public const RECORD_RETENTION_MONTHS = 12;

    public function __construct(private readonly PlateVault $vault) {}

    /**
     * Find-or-create today's row for this car (owner notice: + reason) and add the person's "+1" — serialised per car.
     *
     * @return array{report: ParkingReport, created: bool, counted: bool}
     */
    public function record(
        User $reporter,
        Apartment $apartment,
        string $plate,
        string $bidx,
        ParkingReportCategory $category,
        string $via,
        bool $registered,
        ?string $place = null,
        ?string $note = null,
    ): array {
        $building = CurrentBuilding::get();
        $today = CarbonImmutable::now('Europe/Riga')->toDateString();

        return DB::transaction(function () use ($reporter, $apartment, $plate, $bidx, $category, $via, $registered, $place, $note, $building, $today): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['parking-report:'.$building->id.':'.bin2hex($bidx)]);

            // Owner notices keep one row per reason (the cooldown is per car + reason). A problem report joins the
            // car's report of the day whatever its category (PARK-021: "the same plate the same day merges"),
            // preferring the same category; the first category stays on the row.
            $categories = $via === 'report'
                ? array_map(static fn (ParkingReportCategory $c): string => $c->value, ParkingReportCategory::problem())
                : [$category->value];
            $report = ParkingReport::query()
                ->where('plate_bidx', Bytea::literal($bidx))
                ->whereIn('category', $categories)
                ->where('report_day', $today)
                ->orderByRaw('(category = ?) DESC', [$category->value])
                ->orderBy('created_at')
                ->lockForUpdate()
                ->first();

            $created = false;
            if ($report === null) {
                $id = strtolower((string) Str::ulid());
                $sealed = $this->vault->seal($plate, new VaultContext((int) $building->id, 'parking_reports', $id), $building->settings->plateIndexKeyVersion);
                $report = ParkingReport::query()->create([
                    'id' => $id,
                    'plate_ciphertext' => $sealed->ciphertext,
                    'plate_bidx' => $sealed->bidx,
                    'plate_key_version' => $sealed->keyVersion,
                    'category' => $category,
                    'report_day' => $today,
                    'place' => $place,
                    'note' => $note,
                    'registered' => $registered,
                    'reporter_user_id' => $reporter->id,
                ]);
                $created = true;
            }

            $already = ParkingReportReporter::query()->where('report_id', $report->id)->where('user_id', $reporter->id)->exists();
            if (! $already) {
                ParkingReportReporter::query()->create([
                    'report_id' => $report->id,
                    'user_id' => $reporter->id,
                    'apartment_id' => $apartment->id,
                    'via' => $via,
                ]);
            }

            if (! $created) {
                $fill = [];
                if (! $already) {
                    $fill['reports_count'] = $report->reports_count + 1;
                }
                if ($report->place === null && $place !== null) {
                    $fill['place'] = $place;
                }
                if ($report->note === null && $note !== null) {
                    $fill['note'] = $note;
                }
                if ($fill !== []) {
                    $report->forceFill($fill)->save();
                }
            }

            return ['report' => $report, 'created' => $created, 'counted' => ! $already];
        });
    }

    /**
     * Officer / admin: jauns → pārbaudīts / brīdinājums izlikts / nodots pārvaldniekam / noraidīts (any order).
     */
    public function setStatus(User $officer, ParkingReport $report, ParkingReportStatus $status): void
    {
        $report->forceFill(['status' => $status, 'handled_by' => $officer->id, 'handled_at' => now()])->save();
        AuditLogger::record('parking_report.status', $report, data: ['status' => $status->value]);
    }

    /**
     * "Ziņotāji": the apartments that reported (numbers + when), audited with the reporters as data subjects so each
     * of them sees it under "Kas skatīja manus datus".
     *
     * @return list<array{apartment: int|string, via: string, at: string}>
     */
    public function reporters(User $officer, ParkingReport $report): array
    {
        $rows = ParkingReportReporter::query()->where('report_id', $report->id)->orderBy('created_at')->get();
        $numbers = Apartment::query()->whereIn('id', $rows->pluck('apartment_id'))->pluck('number', 'id');

        $subjects = $rows->pluck('user_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();
        AuditLogger::record('parking_report.reporters', $report, $subjects, data: ['count' => $rows->count()]);

        return $rows->map(static fn (ParkingReportReporter $r): array => [
            'apartment' => $numbers->get($r->apartment_id) ?? '—',
            'via' => $r->via,
            'at' => $r->created_at->timezone('Europe/Riga')->format('d.m.Y H:i'),
        ])->values()->all();
    }

    public function plateOf(ParkingReport $report): string
    {
        return $this->vault->open(
            $report->plate_ciphertext,
            new VaultContext((int) $report->building_id, 'parking_reports', (string) $report->id),
            $report->plate_key_version,
        );
    }

    /**
     * The manager's CSV ("Ziņojumi pārvaldniekam"): ref, day, category, place, reports, owner notices, status, and the
     * plate ONLY for rows with status "nodots pārvaldniekam". Never reporter identities, notes or apartments.
     * Built on demand, never stored; `;` + BOM, formula-safe.
     */
    public function managerCsv(User $officer, int $days = 90): string
    {
        $since = CarbonImmutable::now('Europe/Riga')->subDays(max(1, $days))->toDateString();
        $reports = ParkingReport::query()->where('report_day', '>=', $since)->orderBy('report_day')->orderBy('created_at')->get();

        $rows = [[
            __('neighbours.csv.ref'), __('neighbours.csv.day'), __('neighbours.csv.category'), __('neighbours.csv.place'),
            __('neighbours.csv.reports'), __('neighbours.csv.notices'), __('neighbours.csv.status'), __('neighbours.csv.plate'),
        ]];
        $plates = 0;
        foreach ($reports as $r) {
            $forwarded = $r->status === ParkingReportStatus::Forwarded;
            $plates += $forwarded ? 1 : 0;
            $rows[] = [
                $r->groupRef(),
                $r->report_day->format('d.m.Y'),
                $r->category->label(),
                $r->place ?? '',
                $r->reports_count,
                $r->owner_notices,
                $r->status->label(),
                $forwarded ? $this->plateOf($r) : '',
            ];
        }

        AuditLogger::record('parking_report.export', ['parking_report', 'manager_csv'], data: ['rows' => $reports->count(), 'plates' => $plates, 'days' => $days]);

        return CsvWriter::toString($rows, ';');
    }

    /**
     * Manager CSV downloads by this person in the last 24 hours (cap config majas.parking.reports.export_per_day).
     */
    public function exportsToday(User $officer): int
    {
        return (int) AuditEntry::query()
            ->where('building_id', CurrentBuilding::id())
            ->where('action', 'parking_report.export')
            ->where('actor_user_id', $officer->id)
            ->where('created_at', '>', now()->subDay())
            ->count();
    }

    public static function exportUrl(): string
    {
        return URL::temporarySignedRoute('building.parking-reports-export', now()->addMinutes(10), [
            'building' => CurrentBuilding::get()->slug,
        ]);
    }

    public static function photoUrl(ParkingReport $report): string
    {
        return URL::temporarySignedRoute('building.parking-report-photo', now()->addMinutes(5), [
            'building' => CurrentBuilding::get()->slug,
            'report' => $report->id,
        ]);
    }

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('majas.parking.photo_disk', 'local'));
    }
}
