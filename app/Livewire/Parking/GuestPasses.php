<?php

declare(strict_types=1);

namespace App\Livewire\Parking;

use App\Livewire\Parking\Concerns\ParkingResident;
use App\Models\GuestPass;
use App\Services\Parking\GuestPassService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Viesa caurlaide" — digital guest pass (PARK-022, round 5; house toggle parking_features.guest_passes, OFF by
 * default). A member who may manage the apartment's cars issues a pass for ONE plate for 2 / 4 / 12 / 24 / 48 hours,
 * within the house limits (per apartment per month, at most N active). "Atrodi caurlaidi" then answers "Ir viesa
 * caurlaide (līdz HH:MM)" without the apartment. The issuer sees their own passes (with the plate they typed) and can
 * end one early. The plate arrives as the action argument (x-data="plateForm"), sealed by PlateVault in the service.
 */
#[Layout('layouts::app')]
final class GuestPasses extends Component
{
    use ParkingResident;

    public int $hours = 4;

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public ?string $issuedUntil = null;

    public function mount(): void
    {
        abort_unless(CurrentBuilding::get()->settings->parkingFeature('guest_passes'), 404);
    }

    public function setHours(int $hours): void
    {
        $this->hours = in_array($hours, GuestPass::HOURS, true) ? $hours : 4;
    }

    public function issue(string $plate = ''): void
    {
        $apartment = $this->myApartment();
        abort_if($apartment === null, 403);
        Gate::authorize('create', [GuestPass::class, (int) $apartment->id]);

        $result = app(GuestPassService::class)->issue($this->user(), $apartment, $plate, $this->hours);
        $this->state = $result['status'];
        $this->issuedUntil = $result['pass'] instanceof GuestPass
            ? $result['pass']->ends_at->timezone('Europe/Riga')->format('d.m. H:i')
            : null;
    }

    public function endPass(string $id): void
    {
        $pass = GuestPass::query()->findOrFail($id);
        Gate::authorize('end', $pass);
        app(GuestPassService::class)->end($this->user(), $pass);
        $this->state = 'ended';
        $this->issuedUntil = null;
    }

    public function again(): void
    {
        $this->reset('state', 'issuedUntil');
    }

    public function render(GuestPassService $passes): View
    {
        $apartment = $this->myApartment();
        $settings = CurrentBuilding::get()->settings;
        $canIssue = $apartment !== null && Gate::allows('create', [GuestPass::class, (int) $apartment->id]);

        $mine = $apartment === null ? collect() : GuestPass::query()
            ->where('apartment_id', $apartment->id)->where('issued_by', $this->user()->id)
            ->where('starts_at', '>', now()->subDays(7))
            ->orderByDesc('starts_at')->limit(10)->get();

        return view('livewire.parking.guest-passes', [
            'building' => CurrentBuilding::get(),
            'canIssue' => $canIssue,
            'hoursOptions' => GuestPass::HOURS,
            'mine' => $mine->map(static fn (GuestPass $p): array => [
                'id' => $p->id,
                'plate' => $passes->plateOf($p),
                'hours' => $p->hours,
                'from' => $p->starts_at->timezone('Europe/Riga')->format('d.m. H:i'),
                'until' => $p->endsEffectively()->timezone('Europe/Riga')->format('d.m. H:i'),
                'active' => $p->isActive(),
            ])->all(),
            'used' => $apartment !== null ? $passes->usedThisMonth($apartment) : 0,
            'active' => $apartment !== null ? $passes->activeCount($apartment) : 0,
            'monthLimit' => (int) $settings->parkingLimits['guest_pass_month'],
            'activeLimit' => (int) $settings->parkingLimits['guest_pass_active'],
        ])->title(__('neighbours.pass.title'));
    }
}
