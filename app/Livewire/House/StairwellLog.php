<?php

declare(strict_types=1);

namespace App\Livewire\House;

use App\Enums\StairwellLogKind;
use App\Livewire\House\Concerns\HousePhotoUpload;
use App\Livewire\House\Concerns\HouseResident;
use App\Models\Section;
use App\Models\StairwellLogEntry;
use App\Policies\StairwellLogPolicy;
use App\Services\House\HouseActionResult;
use App\Services\House\HousePhotoStore;
use App\Services\House\StairwellLogService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * "Kāpņu telpas žurnāls" (INFO-011): the OPEN entries of my own stairwell — kind, floor, when, the staff note and a
 * staff-approved photo of found / lost items — plus my own entries (with my private note). A resident adds an entry to
 * their own stairwell only; "Kods uzrakstīts uz sienas" takes no text and no photo (the code is never stored).
 */
#[Layout('layouts::app')]
final class StairwellLog extends Component
{
    use HousePhotoUpload;
    use HouseResident;
    use WithFileUploads;

    public bool $showForm = false;

    public string $kind = '';

    public string $floor = '';

    public string $occurredAt = '';

    public string $details = '';

    /** @var TemporaryUploadedFile|null */
    public $photo = null;

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public bool $photoDropped = false;

    #[Locked]
    public ?string $photoError = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', StairwellLogEntry::class);
        $this->occurredAt = now('Europe/Riga')->format('Y-m-d\TH:i');
        $this->showForm = request()->boolean('new');
    }

    public function openForm(): void
    {
        $this->showForm = true;
        $this->state = null;
        $this->occurredAt = now('Europe/Riga')->format('Y-m-d\TH:i');
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->reset('kind', 'floor', 'details');
        $this->removePhoto();
    }

    public function updatedKind(): void
    {
        if ($this->kind === StairwellLogKind::CodeOnWall->value) {
            $this->details = '';
            $this->removePhoto();
        }
    }

    public function create(StairwellLogService $service): void
    {
        Gate::authorize('create', StairwellLogEntry::class);

        $this->validate([
            'kind' => ['required', Rule::enum(StairwellLogKind::class)],
            'floor' => ['nullable', 'integer', 'between:-2,40'],
            'details' => ['nullable', 'string', 'max:500'],
        ], [], [
            'kind' => __('house.log.kind'),
            'floor' => __('house.request.floor'),
            'details' => __('house.log.details'),
        ]);

        $result = $service->create($this->user(), [
            'kind' => $this->kind,
            'floor' => $this->floor !== '' ? $this->floor : null,
            'occurred_at' => $this->occurredAt,
            'details' => $this->details,
        ], $this->kind === StairwellLogKind::CodeOnWall->value ? null : $this->photoPath());

        $this->state = $result->status;
        $this->photoError = $result->status === HouseActionResult::PHOTO_REJECTED ? $result->photoReason : null;
        $this->photoDropped = $result->photoDropped;

        if ($result->status === HouseActionResult::CREATED) {
            $this->showForm = false;
            $this->reset('kind', 'floor', 'details');
            $this->removePhoto();
        }
    }

    public function render(): View
    {
        $building = CurrentBuilding::get();
        $user = $this->user();
        $sectionId = app(StairwellLogPolicy::class)->residentSectionId($user);

        $open = $sectionId !== null
            ? StairwellLogEntry::query()->open()->where('section_id', $sectionId)->orderByDesc('occurred_at')->limit(50)->get()
            : collect();
        $mine = StairwellLogEntry::query()->where('created_by_user_id', $user->id)->orderByDesc('occurred_at')->limit(20)->get();

        $photos = [];
        foreach ($open->merge($mine) as $entry) {
            if (! isset($photos[$entry->id]) && Gate::allows('viewPhoto', $entry)) {
                $photos[$entry->id] = HousePhotoStore::url('log', $entry->id);
            }
        }

        return view('livewire.house.stairwell-log', [
            'building' => $building,
            'section' => $sectionId !== null ? Section::query()->find($sectionId) : null,
            'open' => $open,
            'mine' => $mine,
            'photos' => $photos,
            'userId' => (int) $user->id,
            'canCreate' => Gate::allows('create', StairwellLogEntry::class),
            'isPending' => $user->membershipFor($building)?->isPending() ?? false,
            'kinds' => StairwellLogKind::cases(),
            'codeKind' => $this->kind === StairwellLogKind::CodeOnWall->value,
        ])->title(__('house.log.title'));
    }
}
