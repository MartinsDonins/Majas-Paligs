<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\HouseRequestResource\Pages;

use App\Filament\Manage\Resources\HouseRequestResource;
use Filament\Resources\Pages\ListRecords;

final class ListHouseRequests extends ListRecords
{
    protected static string $resource = HouseRequestResource::class;
}
