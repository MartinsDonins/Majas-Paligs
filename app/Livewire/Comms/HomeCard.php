<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\Announcement;
use App\Models\HouseEvent;
use App\Models\Poll;
use App\Models\User;
use App\Services\Comms\CommsAudience;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Home card "Mājas ziņas" (round 5): up to two pinned / newest announcements, the next three calendar entries of the
 * coming 14 days and the number of open polls — only for the modules the house switched on. Renders nothing when
 * none is on (the Home stays as it was).
 */
final class HomeCard extends Component
{
    public function render(): View
    {
        $building = CurrentBuilding::get();
        /** @var User $user */
        $user = auth()->user();
        $s = $building->settings;
        $now = CarbonImmutable::now();
        $sections = $s->commsEnabled() ? CommsAudience::sectionIdsFor($user, $building) : [];

        return view('livewire.comms.home-card', [
            'building' => $building,
            'enabled' => $s->commsEnabled(),
            'announcements' => $s->moduleEnabled('announcements')
                ? Announcement::query()->visible($now)->forSections($sections)->orderByDesc('pinned')->orderByDesc('published_at')->limit(2)->get()
                : collect(),
            'events' => $s->moduleEnabled('calendar')
                ? HouseEvent::query()->upcoming($now)->forSections($sections)->where('starts_at', '<=', $now->addDays(14))->orderBy('starts_at')->limit(3)->get()
                : collect(),
            'openPolls' => $s->moduleEnabled('polls')
                ? Poll::query()->forSections($sections)->whereNull('closed_at')->where('opens_at', '<=', $now)->where('closes_at', '>', $now)->count()
                : 0,
            'showAnnouncements' => $s->moduleEnabled('announcements'),
            'showCalendar' => $s->moduleEnabled('calendar'),
            'showPolls' => $s->moduleEnabled('polls'),
        ]);
    }
}
