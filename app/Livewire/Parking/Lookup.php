<?php

declare(strict_types=1);

namespace App\Livewire\Parking;

use App\Enums\LookupReason;
use App\Livewire\Parking\Concerns\ParkingResident;
use App\Models\Permit;
use App\Models\PlateLookup;
use App\Services\Parking\Completeness;
use App\Services\Parking\GuestPermitReportService;
use App\Services\Parking\GuestReportResult;
use App\Services\Parking\LookupResult;
use App\Services\Parking\PlateLookupService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Stāvvieta — "Atrodi caurlaidi" (R4, owner request 2026-12-09; was "Pārbaudīt auto", DESIGN-SYSTEM §6.6, MVP-SPEC
 * C.3). Two tabs on one page (server state, no inline Alpine):
 *
 * - **Auto numurs** — one plate input → a big "Ir caurlaide" / "Nav caurlaides" (= the plate is / is not in the house's
 *   verified register; never an apartment, permit type or history). The reason is optional and defaults to
 *   "Nepazīstams auto"; the shared quota (settings.lookup_quota, docs/SECURITY.md) ends in a calm countdown.
 * - **Viesa caurlaide** — guest permit number + plate → GuestPermitReportService: "Paldies, atzīmēts" + only whether
 *   that guest permit NUMBER is in the register.
 *
 * Plates arrive as action arguments (x-data="plateForm") and are never kept in component state.
 */
#[Layout('layouts::app')]
final class Lookup extends Component
{
    use ParkingResident;

    public const TABS = ['find', 'guest'];

    #[Url(as: 'tab', except: 'find')]
    public string $tab = 'find';

    public string $reason = 'unknown_car';

    /** The guest permit number (not personal data; the plate is never bound). */
    public string $guestNumber = '';

    #[Locked]
    public ?bool $registered = null;

    #[Locked]
    public ?bool $guestFound = null;

    /** Round 5 (PARK-022): "Ir viesa caurlaide (līdz HH:MM)" — Riga time only, never the apartment. */
    #[Locked]
    public ?string $guestUntil = null;

    #[Locked]
    public ?int $retryAfter = null;

    #[Locked]
    public ?string $error = null;

    public function mount(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'find';
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'find';
        $this->reset('registered', 'guestFound', 'guestUntil', 'error');
    }

    public function setReason(string $reason): void
    {
        $this->reason = in_array($reason, self::reasons(), true) ? $reason : 'unknown_car';
    }

    public function check(string $plate = ''): void
    {
        Gate::authorize('lookup', PlateLookup::class);
        $this->error = null;
        $this->registered = null;
        $this->guestUntil = null;

        $result = app(PlateLookupService::class)->lookup($this->user(), $plate, LookupReason::tryFrom($this->reason) ?? LookupReason::UnknownCar);

        match ($result->status) {
            LookupResult::INVALID => $this->error = 'invalid',
            LookupResult::RATE_LIMITED => $this->retryAfter = $result->retryAfter,
            default => [$this->registered, $this->retryAfter, $this->guestUntil] = [$result->registered, null, $result->guestUntil?->timezone('Europe/Riga')->format('H:i')],
        };
    }

    /**
     * "Viesa caurlaide": the typed plate arrives as the action argument, the permit number from the form.
     */
    public function reportGuest(string $plate = ''): void
    {
        Gate::authorize('reportGuest', Permit::class);
        $this->error = null;
        $this->guestFound = null;

        $result = app(GuestPermitReportService::class)->report($this->user(), $this->guestNumber, $plate);

        match ($result->status) {
            GuestReportResult::INVALID_PLATE => $this->error = 'invalid',
            GuestReportResult::INVALID_NUMBER => $this->error = 'invalid_number',
            GuestReportResult::RATE_LIMITED => $this->retryAfter = $result->retryAfter,
            default => [$this->guestFound, $this->retryAfter, $this->guestNumber] = [$result->permitFound, null, ''],
        };
    }

    public function again(): void
    {
        $this->reset('registered', 'guestFound', 'guestUntil', 'error');
    }

    /**
     * @return list<string>
     */
    public static function reasons(): array
    {
        return [LookupReason::UnknownCar->value, LookupReason::Blocking->value, LookupReason::OwnCheck->value, LookupReason::Other->value];
    }

    public function render(Completeness $completeness): View
    {
        return view('livewire.parking.lookup', [
            'building' => CurrentBuilding::get(),
            'canLookup' => Gate::allows('lookup', PlateLookup::class),
            'canReport' => Gate::allows('reportGuest', Permit::class),
            'completeness' => $completeness->forBuilding(),
            'reasons' => self::reasons(),
            'features' => array_filter(CurrentBuilding::get()->settings->parkingFeatures),
        ])->title(__('parking.lookup.title'));
    }
}
