<?php

declare(strict_types=1);

namespace App\Livewire\Parking;

use App\Enums\ParkingReportCategory;
use App\Livewire\Parking\Concerns\ParkingResident;
use App\Models\ParkingReport;
use App\Services\Parking\OwnerNoticeService;
use App\Services\Parking\ParkingReportResult;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Paziņot auto īpašniekam" (PARK-020, round 5; house toggle parking_features.owner_notice, OFF by default). The
 * resident types a plate and picks a reason (signalizācija / gaismas / logs / izbrauktuve / bojājums / cits) plus an
 * optional short note (no phone numbers or links). If the car belongs to an apartment of this house, its verified
 * members get a notice with the reason, time and house — never who sent it. The resident sees only "Paziņojums
 * nosūtīts" or "Auto nav reģistrēts šajā mājā — paziņojums nav nosūtīts". The plate arrives as the action argument
 * (x-data="plateForm") and is never kept in component state.
 */
#[Layout('layouts::app')]
final class NotifyOwner extends Component
{
    use ParkingResident;

    public string $reason = '';

    public string $note = '';

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public ?string $textError = null;

    #[Locked]
    public ?int $retryAfter = null;

    public function mount(): void
    {
        abort_unless(CurrentBuilding::get()->settings->parkingFeature('owner_notice'), 404);
    }

    public function setReason(string $reason): void
    {
        $case = ParkingReportCategory::tryFrom($reason);
        $this->reason = $case !== null && in_array($case, ParkingReportCategory::ownerNotice(), true) ? $case->value : '';
    }

    public function send(string $plate = ''): void
    {
        Gate::authorize('notifyOwner', ParkingReport::class);
        $apartment = $this->myApartment();
        abort_if($apartment === null, 403);

        $this->textError = null;
        $reason = ParkingReportCategory::tryFrom($this->reason);
        if ($reason === null) {
            $this->state = 'no_reason';

            return;
        }

        $result = app(OwnerNoticeService::class)->notify($this->user(), $apartment, $plate, $reason, $this->note);

        $this->retryAfter = $result->status === ParkingReportResult::RATE_LIMITED ? $result->retryAfter : null;
        $this->textError = $result->textError;
        $this->state = $result->status;

        if (in_array($result->status, [ParkingReportResult::SENT, ParkingReportResult::NOT_REGISTERED], true)) {
            $this->note = '';
        }
    }

    public function again(): void
    {
        $this->reset('state', 'textError', 'reason', 'note');
    }

    public function render(): View
    {
        return view('livewire.parking.notify-owner', [
            'building' => CurrentBuilding::get(),
            'canSend' => Gate::allows('notifyOwner', ParkingReport::class) && $this->myApartment() !== null,
            'reasons' => ParkingReportCategory::ownerNotice(),
        ])->title(__('neighbours.notify.title'));
    }
}
