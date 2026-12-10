<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\HouseEvent;
use App\Models\User;
use App\Services\Comms\CommsAudience;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Notikumu kalendārs" (INFO-006, /b/{slug}/calendar): upcoming planned outages, meetings, BIS vote deadlines and
 * maintenance visits of the house and the person's stairwell(s), grouped by day, plus the last 30 days folded away.
 * A list, not a month grid: readable at 320 px and with a screen reader.
 */
#[Layout('layouts::app')]
final class Calendar extends Component
{
    public function render(): View
    {
        $building = CurrentBuilding::get();
        /** @var User $user */
        $user = auth()->user();
        Gate::authorize('viewAny', HouseEvent::class);
        $sections = CommsAudience::sectionIdsFor($user, $building);
        $now = CarbonImmutable::now();

        $upcoming = HouseEvent::query()->upcoming($now)->forSections($sections)->with('section:id,number')
            ->orderBy('starts_at')->limit(100)->get();
        $past = HouseEvent::query()->forSections($sections)->whereNull('cancelled_at')
            ->where('starts_at', '<', $now->setTimezone('Europe/Riga')->startOfDay()->utc())->where('starts_at', '>=', $now->subDays(30))
            ->whereNotIn('id', $upcoming->pluck('id'))->with('section:id,number')->orderByDesc('starts_at')->limit(30)->get();

        return view('livewire.comms.calendar', [
            'building' => $building,
            'days' => $upcoming->groupBy(static fn (HouseEvent $e): string => $e->starts_at->setTimezone('Europe/Riga')->toDateString()),
            'past' => $past,
            'canManage' => Gate::allows('manage', HouseEvent::class),
        ])->title(__('comms.calendar.title'));
    }
}
