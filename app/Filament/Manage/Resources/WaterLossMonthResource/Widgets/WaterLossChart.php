<?php

declare(strict_types=1);

namespace App\Filament\Manage\Resources\WaterLossMonthResource\Widgets;

use App\Services\House\WaterLossService;
use Filament\Widgets\Widget;

/**
 * The same server-rendered SVG trend the residents see (average loss charge per apartment), above the month list.
 * Not discovered (lives under the resource), so it never lands on the panel dashboard.
 */
final class WaterLossChart extends Widget
{
    protected string $view = 'filament.manage.house.water-chart-widget';

    protected int|string|array $columnSpan = 'full';

    /** Rendered with the page (server-side SVG, nothing to load later). */
    protected static bool $isLazy = false;

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $service = app(WaterLossService::class);

        return [
            'bars' => WaterLossService::chartBars($service->series(24)),
            'summary' => $service->summary(),
        ];
    }
}
