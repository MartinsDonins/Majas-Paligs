<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\ParkingReportResource\Pages;

use App\Filament\Manage\Resources\Concerns\RedirectsBelowParkingL1;
use App\Filament\Manage\Resources\ParkingReportResource;
use App\Models\ParkingReport;
use App\Services\Parking\ParkingReportService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

final class ListParkingReports extends ListRecords
{
    use RedirectsBelowParkingL1;

    protected static string $resource = ParkingReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Signed 10-minute URL; the route adds step-up, the policy and the per-person daily cap.
            Action::make('export')
                ->label(__('neighbours.admin.report.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (): bool => Gate::allows('export', ParkingReport::class))
                ->modalDescription(__('neighbours.admin.report.export_help'))
                ->modalSubmitActionLabel(__('neighbours.admin.report.export_go'))
                ->action(fn () => $this->redirect(ParkingReportService::exportUrl())),
        ];
    }
}
