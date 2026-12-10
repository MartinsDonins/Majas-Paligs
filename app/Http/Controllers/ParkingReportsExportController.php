<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Building;
use App\Models\ParkingReport;
use App\Models\User;
use App\Services\Parking\ParkingReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /b/{building}/files/parking-reports/export — the manager's CSV of the report queue (last 90 days). 10-minute
 * signed URL + step-up (route middleware), ParkingReportPolicy::export (parking_officer / building_admin, gate L1) and
 * a per-person daily cap. Generated now, never stored; no reporter identities; plates only on forwarded rows.
 */
final class ParkingReportsExportController
{
    public function __invoke(Request $request, Building $building, ParkingReportService $reports): Response
    {
        /** @var User $user */
        $user = $request->user();

        Gate::forUser($user)->authorize('export', ParkingReport::class);
        abort_if($reports->exportsToday($user) >= (int) config('majas.parking.reports.export_per_day', 5), 429);

        $csv = $reports->managerCsv($user);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="parking-reports-'.now('Europe/Riga')->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
