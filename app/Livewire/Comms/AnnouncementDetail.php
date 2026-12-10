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
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One announcement (/b/{slug}/info/{ulid}) — also the welcome page by its id. Opening it counts as "read" (one row
 * per person, shown ONLY as a number to staff: "Atvēruši 12"). Drafts, expired notices, other stairwells' notices
 * and other houses' rows answer 404.
 */
#[Layout('layouts::app')]
final class AnnouncementDetail extends Component
{
    #[Locked]
    public string $announcementId = '';

    public function mount(string $announcement, AnnouncementService $service): void
    {
        $model = Announcement::query()->findOrFail($announcement);
        abort_unless(($model->isWelcome() || $model->isPublished()) && Gate::allows('view', $model), 404);
        $this->announcementId = $model->id;

        /** @var User $user */
        $user = auth()->user();
        $service->markRead($user, $model);
    }

    public function render(): View
    {
        $announcement = Announcement::query()->with('section:id,number')->withCount('reads')->findOrFail($this->announcementId);
        abort_unless(Gate::allows('view', $announcement), 404);
        $locale = app()->getLocale();

        return view('livewire.comms.announcement-detail', [
            'building' => CurrentBuilding::get(),
            'announcement' => $announcement,
            'title' => (string) $announcement->getTranslation('title', $locale),
            'body' => (string) $announcement->getTranslation('body', $locale),
            'canSeeCount' => Gate::allows('update', $announcement),
        ])->title((string) $announcement->getTranslation('title', $locale));
    }
}
