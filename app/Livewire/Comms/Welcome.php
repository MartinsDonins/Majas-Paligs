<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Models\Announcement;
use App\Models\User;
use App\Services\Comms\AnnouncementService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Jaunajiem kaimiņiem" (INFO-002, /b/{slug}/info/welcome): the house's own welcome text written by the
 * building_admin (manager contact, emergency numbers, rules, BIS steps …) plus fixed app facts. Empty → a calm
 * placeholder and, for the admin, the link to write it.
 */
#[Layout('layouts::app')]
final class Welcome extends Component
{
    public function mount(AnnouncementService $service): void
    {
        Gate::authorize('viewAny', Announcement::class);
        $page = AnnouncementService::welcome();
        /** @var User $user */
        $user = auth()->user();
        if ($page !== null) {
            $service->markRead($user, $page);
        }
    }

    public function render(): View
    {
        $building = CurrentBuilding::get();
        $page = AnnouncementService::welcome();
        $locale = app()->getLocale();

        return view('livewire.comms.welcome', [
            'building' => $building,
            'page' => $page,
            'title' => $page !== null ? (string) $page->getTranslation('title', $locale) : __('comms.welcome.title'),
            'body' => $page !== null ? (string) $page->getTranslation('body', $locale) : null,
            'canEdit' => Gate::allows('editWelcome', Announcement::class),
            'editUrl' => url('/admin/b/'.$building->slug.'/announcements'),
        ])->title(__('comms.welcome.title'));
    }
}
