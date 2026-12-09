<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\PermitResource\Pages;

use App\Filament\Manage\Pages\PermitQuickEntryPage;
use App\Filament\Manage\Resources\Concerns\RedirectsBelowParkingL1;
use App\Filament\Manage\Resources\PermitResource;
use App\Models\Permit;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

final class ListPermits extends ListRecords
{
    use RedirectsBelowParkingL1;

    protected static string $resource = PermitResource::class;

    /**
     * R4: the fast path for a stack of paper permits sits next to the list.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('quickEntry')
                ->label(__('parking.quick.nav'))
                ->icon(Heroicon::OutlinedBolt)
                ->url(fn (): string => PermitQuickEntryPage::getUrl())
                ->visible(fn (): bool => Gate::allows('create', Permit::class)),
        ];
    }
}
