<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\StairwellLogResource\Pages;

use App\Filament\Manage\Resources\StairwellLogResource;
use Filament\Resources\Pages\ListRecords;

final class ListStairwellLogEntries extends ListRecords
{
    protected static string $resource = StairwellLogResource::class;
}
