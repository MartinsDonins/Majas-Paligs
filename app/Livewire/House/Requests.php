<?php

declare(strict_types=1);

namespace App\Livewire\House;

use App\Enums\HouseRequestCategory;
use App\Enums\HouseRequestPlace;
use App\Livewire\House\Concerns\HousePhotoUpload;
use App\Livewire\House\Concerns\HouseResident;
use App\Models\HouseRequest;
use App\Models\HouseRequestSupport;
use App\Services\House\HouseActionResult;
use App\Services\House\HouseRequestService;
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
 * "Pieteikumi pārvaldniekam" (MGR-002): the house's requests with status, "Pieteikts RNP · Nr. …" and the number of
 * apartments affected — never who. A resident files a request for their own stairwell (category, place, floor, a
 * private note, optional photo); before that the page shows open requests of the same category so a neighbour
 * presses "Arī mani skar" instead of filing a duplicate.
 */
#[Layout('layouts::app')]
final class Requests extends Component
{
    use HousePhotoUpload;
    use HouseResident;
    use WithFileUploads;

    public string $filter = 'open';

    public bool $showForm = false;

    public string $category = '';

    public string $place = '';

    public string $floor = '';

    public string $details = '';

    /** @var TemporaryUploadedFile|null */
    public $photo = null;

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public ?string $createdRequest = null;

    #[Locked]
    public bool $photoDropped = false;

    #[Locked]
    public ?string $photoError = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', HouseRequest::class);
        $this->showForm = request()->boolean('new');
    }

    public function showFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['open', 'mine', 'closed'], true) ? $filter : 'open';
    }

    public function openForm(): void
    {
        $this->showForm = true;
        $this->state = null;
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->reset('category', 'place', 'floor', 'details');
        $this->removePhoto();
    }

    public function create(HouseRequestService $service): void
    {
        Gate::authorize('create', HouseRequest::class);
        $apartment = $this->myApartment();
        abort_if($apartment === null, 403);

        $this->validate([
            'category' => ['required', Rule::enum(HouseRequestCategory::class)],
            'place' => ['nullable', Rule::enum(HouseRequestPlace::class)],
            'floor' => ['nullable', 'integer', 'between:-2,40'],
            'details' => ['nullable', 'string', 'max:500'],
        ], [], [
            'category' => __('house.request.category'),
            'place' => __('house.request.place'),
            'floor' => __('house.request.floor'),
            'details' => __('house.request.details'),
        ]);

        $result = $service->create($this->user(), $apartment, [
            'category' => $this->category,
            'place' => $this->place !== '' ? $this->place : null,
            'floor' => $this->floor !== '' ? $this->floor : null,
            'details' => $this->details,
        ], $this->photoPath());

        $this->state = $result->status;
        $this->photoError = $result->status === HouseActionResult::PHOTO_REJECTED ? $result->photoReason : null;
        $this->photoDropped = $result->photoDropped;

        if ($result->status === HouseActionResult::CREATED) {
            $this->createdRequest = $result->id;
            $this->showForm = false;
            $this->reset('category', 'place', 'floor', 'details');
            $this->removePhoto();
        }
    }

    /**
     * "Arī mani skar" from the list (also on the detail page). The id is re-read through the building scope and
     * re-authorised; a foreign or closed request answers 404 / 403.
     */
    public function support(string $id, HouseRequestService $service): void
    {
        $request = HouseRequest::query()->findOrFail($id);
        Gate::authorize('support', $request);
        $service->support($this->user(), $request);
    }

    public function render(HouseRequestService $service): View
    {
        $building = CurrentBuilding::get();
        $user = $this->user();
        $apartment = $this->anyApartment();
        $myApartmentId = $user->approvedMembershipFor($building)?->apartment_id;

        $requests = HouseRequest::query()
            ->with('section:id,number')
            ->when($this->filter === 'open', fn ($q) => $q->where('is_open', true))
            ->when($this->filter === 'closed', fn ($q) => $q->where('is_open', false))
            ->when($this->filter === 'mine', fn ($q) => $q->where('created_by_user_id', $user->id))
            ->orderByDesc('is_open')->orderByDesc('created_at')
            ->limit(60)
            ->get(['id', 'section_id', 'category', 'place', 'floor', 'status', 'is_open', 'manager_ref', 'reported_at', 'resolved_at', 'public_note', 'created_by_user_id', 'created_at']);

        $counts = HouseRequestService::supportCounts($requests);
        $supported = $myApartmentId !== null && $requests->isNotEmpty()
            ? HouseRequestSupport::query()->where('apartment_id', $myApartmentId)->whereIn('house_request_id', $requests->pluck('id'))->pluck('house_request_id')->all()
            : [];

        // Same category, still open — "Varbūt tas jau ir pieteikts?" (own stairwell or the whole house).
        $similar = collect();
        $category = HouseRequestCategory::tryFrom($this->category);
        if ($this->showForm && $category !== null) {
            $similar = HouseRequest::query()->open()->where('category', $category->value)
                ->where(fn ($q) => $q->whereNull('section_id')->when($apartment !== null, fn ($q) => $q->orWhere('section_id', $apartment->section_id)))
                ->with('section:id,number')->orderByDesc('created_at')->limit(5)
                ->get(['id', 'section_id', 'category', 'place', 'floor', 'status', 'is_open', 'manager_ref', 'reported_at', 'created_at']);
            $counts += HouseRequestService::supportCounts($similar);
        }

        return view('livewire.house.requests', [
            'building' => $building,
            'requests' => $requests,
            'counts' => $counts,
            'supported' => $supported,
            'similar' => $similar,
            'canCreate' => Gate::allows('create', HouseRequest::class) && $this->myApartment() !== null,
            'isPending' => $user->membershipFor($building)?->isPending() ?? false,
            'apartment' => $apartment,
            'categories' => HouseRequestCategory::cases(),
            'places' => HouseRequestPlace::cases(),
            'userId' => (int) $user->id,
        ])->title(__('house.request.title'));
    }
}
