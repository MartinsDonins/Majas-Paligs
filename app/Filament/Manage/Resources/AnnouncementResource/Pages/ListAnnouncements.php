<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\AnnouncementResource\Pages;

use App\Filament\Manage\Resources\AnnouncementResource;
use Filament\Resources\Pages\ListRecords;

final class ListAnnouncements extends ListRecords
{
    protected static string $resource = AnnouncementResource::class;
}
