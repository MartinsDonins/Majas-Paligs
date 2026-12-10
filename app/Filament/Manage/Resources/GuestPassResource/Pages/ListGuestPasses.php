<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\GuestPassResource\Pages;

use App\Filament\Manage\Resources\Concerns\RedirectsBelowParkingL1;
use App\Filament\Manage\Resources\GuestPassResource;
use Filament\Resources\Pages\ListRecords;

final class ListGuestPasses extends ListRecords
{
    use RedirectsBelowParkingL1;

    protected static string $resource = GuestPassResource::class;
}
