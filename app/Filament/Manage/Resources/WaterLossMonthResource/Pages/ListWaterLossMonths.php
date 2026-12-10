<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\WaterLossMonthResource\Pages;

use App\Filament\Manage\Resources\WaterLossMonthResource;
use App\Filament\Manage\Resources\WaterLossMonthResource\Widgets\WaterLossChart;
use Filament\Resources\Pages\ListRecords;

final class ListWaterLossMonths extends ListRecords
{
    protected static string $resource = WaterLossMonthResource::class;

    protected function getHeaderWidgets(): array
    {
        return [WaterLossChart::class];
    }
}
