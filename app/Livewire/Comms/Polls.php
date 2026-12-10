<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\Poll;
use App\Models\PollVote;
use App\Models\User;
use App\Services\Comms\CommsAudience;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Aptaujas" (INFO-010, /b/{slug}/polls): open polls first, then the closed ones (results stay visible as counts).
 * Every card carries the "Nav oficiāls balsojums — oficiāli balso BIS" label.
 */
#[Layout('layouts::app')]
final class Polls extends Component
{
    public function render(): View
    {
        $building = CurrentBuilding::get();
        /** @var User $user */
        $user = auth()->user();
        Gate::authorize('viewAny', Poll::class);
        $now = CarbonImmutable::now();

        $polls = Poll::query()->started($now)->forSections(CommsAudience::sectionIdsFor($user, $building))
            ->withCount('votes')->orderByDesc('closes_at')->limit(60)->get();
        $membership = $user->membershipFor($building);
        $votedPolls = $membership !== null
            ? PollVote::query()->where('apartment_id', $membership->apartment_id)->whereIn('poll_id', $polls->pluck('id'))->pluck('poll_id')->all()
            : [];

        return view('livewire.comms.polls', [
            'building' => $building,
            'open' => $polls->filter(static fn (Poll $p): bool => $p->isOpen($now))->sortBy('closes_at')->values(),
            'closed' => $polls->filter(static fn (Poll $p): bool => $p->isClosed($now))->values(),
            'voted' => array_flip($votedPolls),
        ])->title(__('comms.polls.title'));
    }
}
