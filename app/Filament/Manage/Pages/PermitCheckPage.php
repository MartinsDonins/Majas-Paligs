<?php

declare(strict_types=1);

namespace App\Filament\Manage\Pages;

use App\Filament\Manage\Resources\ParkingExportResource;
use App\Models\ParkingExport;
use App\Models\Permit;
use App\Services\Parking\PermitListCheck;
use App\Tenancy\CurrentBuilding;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * "Pārbaudīt sarakstu" (PARK-023, round 5) — parking_officer / building_admin (PermitPolicy::viewAny, gate L1). Four
 * lists to clean before the permit list goes to the manager (PermitListCheck); the CSV for the manager stays the
 * existing four-eyes ParkingExport (PARK-013) — this page only links to it. No plates.
 */
final class PermitCheckPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 52;

    protected static ?string $slug = 'parking-permit-check';

    protected string $view = 'filament.manage.pages.permit-check';

    public static function getNavigationGroup(): string
    {
        return __('admin.nav.parking');
    }

    public static function getNavigationLabel(): string
    {
        return __('neighbours.admin.check.title');
    }

    public function getTitle(): string
    {
        return __('neighbours.admin.check.title');
    }

    public static function canAccess(): bool
    {
        return CurrentBuilding::find() !== null && Gate::allows('viewAny', Permit::class);
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function lists(): array
    {
        return app(PermitListCheck::class)->run();
    }

    public function exportUrl(): ?string
    {
        return Gate::allows('viewAny', ParkingExport::class) ? ParkingExportResource::getUrl('index', tenant: CurrentBuilding::get()) : null;
    }
}
