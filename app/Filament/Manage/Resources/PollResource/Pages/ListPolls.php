<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\PollResource\Pages;

use App\Filament\Manage\Resources\PollResource;
use Filament\Resources\Pages\ListRecords;

final class ListPolls extends ListRecords
{
    protected static string $resource = PollResource::class;
}
