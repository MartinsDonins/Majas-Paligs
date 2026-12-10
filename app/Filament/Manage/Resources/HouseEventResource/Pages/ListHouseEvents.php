<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\HouseEventResource\Pages;

use App\Filament\Manage\Resources\HouseEventResource;
use Filament\Resources\Pages\ListRecords;

final class ListHouseEvents extends ListRecords
{
    protected static string $resource = HouseEventResource::class;
}
