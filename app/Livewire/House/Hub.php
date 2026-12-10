<?php

declare(strict_types=1);

namespace App\Livewire\House;

use App\Livewire\House\Concerns\HouseResident;
use App\Models\HouseRequest;
use App\Models\StairwellLogEntry;
use App\Policies\StairwellLogPolicy;
use App\Services\House\WaterLossService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Māja" (/b/{slug}/house): one card per round-5 module this house switched on — open requests to the manager, open
 * entries of MY stairwell's log, the latest water-loss figures — with the next action. Counts only.
 */
#[Layout('layouts::app')]
final class Hub extends Component
{
    use HouseResident;

    public function render(WaterLossService $water): View
    {
        $building = CurrentBuilding::get();
        $settings = $building->settings;
        $sectionId = app(StairwellLogPolicy::class)->residentSectionId($this->user());

        return view('livewire.house.hub', [
            'building' => $building,
            'requestsOn' => $settings->moduleEnabled('requests'),
            'logOn' => $settings->moduleEnabled('stairwell_log'),
            'waterOn' => $settings->moduleEnabled('water'),
            'openRequests' => $settings->moduleEnabled('requests') ? HouseRequest::query()->open()->count() : 0,
            'reportedRequests' => $settings->moduleEnabled('requests') ? HouseRequest::query()->open()->whereNotNull('manager_ref')->count() : 0,
            'openLog' => $settings->moduleEnabled('stairwell_log') && $sectionId !== null
                ? StairwellLogEntry::query()->open()->where('section_id', $sectionId)->count() : 0,
            'water' => $settings->moduleEnabled('water') ? $water->summary() : null,
        ])->title(__('house.hub.title'));
    }
}
