<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\User;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\CommsAudience;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Paziņojumu dēlis" (INFO-004, /b/{slug}/info): every valid announcement of the house and of the person's
 * stairwell(s), pinned first, newest next, a "Jauns" mark for the ones this person has not opened, and the
 * "Jaunajiem kaimiņiem" card on top. A newcomer (also a pending member) sees all of it — the history the chat
 * could not give them.
 */
#[Layout('layouts::app')]
final class Board extends Component
{
    public function render(): View
    {
        $building = CurrentBuilding::get();
        /** @var User $user */
        $user = auth()->user();
        Gate::authorize('viewAny', Announcement::class);

        $announcements = Announcement::query()->visible()
            ->forSections(CommsAudience::sectionIdsFor($user, $building))
            ->with('section:id,number')
            ->orderByDesc('pinned')->orderByDesc('published_at')
            ->limit(100)->get();
        $read = AnnouncementRead::query()->where('user_id', $user->id)->whereIn('announcement_id', $announcements->pluck('id'))->pluck('announcement_id')->all();

        return view('livewire.comms.board', [
            'building' => $building,
            'announcements' => $announcements,
            'read' => array_flip($read),
            'welcome' => AnnouncementService::welcome(),
            'canManage' => Gate::allows('manage', Announcement::class),
        ])->title(__('comms.board.title'));
    }
}
