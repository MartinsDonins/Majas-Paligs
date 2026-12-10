<?php

declare(strict_types=1);

namespace App\Livewire\House;

use App\Livewire\House\Concerns\HouseResident;
use App\Models\HouseRequest;
use App\Services\House\HousePhotoStore;
use App\Services\House\HouseRequestService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One request (/b/{slug}/requests/{ulid}): status timeline, "Pieteikts RNP · Nr. … · datums", the number of
 * apartments affected and "Arī mani skar". The reporter (and staff) also see the private note and the photo
 * (5-minute signed URL); other residents never do. A request of another building is invisible (scope → 404).
 */
#[Layout('layouts::app')]
final class RequestDetail extends Component
{
    use HouseResident;

    #[Locked]
    public string $requestId = '';

    public function mount(string $houseRequest): void
    {
        $model = HouseRequest::query()->findOrFail($houseRequest);
        Gate::authorize('view', $model);
        $this->requestId = $model->id;
    }

    public function support(string $id, HouseRequestService $service): void
    {
        $request = HouseRequest::query()->findOrFail($this->requestId);
        Gate::authorize('support', $request);
        $service->support($this->user(), $request);
    }

    public function render(HouseRequestService $service): View
    {
        $request = HouseRequest::query()->with('section:id,number')->findOrFail($this->requestId);
        Gate::authorize('view', $request);
        $canDetails = Gate::allows('viewDetails', $request);

        return view('livewire.house.request-detail', [
            'building' => CurrentBuilding::get(),
            'request' => $request,
            'count' => HouseRequestService::supportCounts(collect([$request]))[$request->id] ?? 0,
            'supported' => $service->supportedBy($this->user(), $request),
            'canSupport' => Gate::allows('support', $request),
            'details' => $canDetails ? $request->details : null,
            'photoUrl' => $canDetails && Gate::allows('viewPhoto', $request) ? HousePhotoStore::url('requests', $request->id) : null,
            'mine' => (int) $request->created_by_user_id === (int) $this->user()->id,
        ])->title($request->category->label());
    }
}
