<?php

declare(strict_types=1);

namespace App\Livewire\Comms;

use App\Enums\PushCategory;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\Push\HousePush;
use App\Services\Comms\Push\PushSubscriptionService;
use App\Services\Comms\Push\VapidConfig;
use App\Support\ParkingTools;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Ziņas telefonā" (UI-006, /b/{slug}/notifications): turn Web Push on for THIS phone (explicit button — the browser
 * permission is never asked on page load), choose categories (nothing is on by default), quiet hours and the
 * optional e-mail digest; list / remove the person's phones. The browser subscription is passed to subscribe() as
 * an action ARGUMENT, so it is never part of the component snapshot.
 */
#[Layout('layouts::app')]
final class NotificationSettings extends Component
{
    /** @var list<string> */
    public array $categories = [];

    public bool $quiet = false;

    public string $quietFrom = '22:00';

    public string $quietTo = '08:00';

    public bool $emailDigest = false;

    public ?string $status = null;

    public function mount(): void
    {
        /** @var User $user */
        $user = auth()->user();
        $prefs = NotificationPreference::for($user);
        $this->categories = array_values(array_intersect($prefs->categories, PushCategory::values()));
        $this->quiet = $prefs->quiet_from !== null;
        if ($prefs->quiet_from !== null && $prefs->quiet_to !== null) {
            $this->quietFrom = self::hhmm($prefs->quiet_from);
            $this->quietTo = self::hhmm($prefs->quiet_to);
        }
        $this->emailDigest = $prefs->email_digest;
    }

    public function save(): void
    {
        /** @var User $user */
        $user = auth()->user();
        abort_if($user->isTombstone(), 403);

        $this->validate([
            'categories' => ['array'],
            'categories.*' => ['string', 'in:'.implode(',', PushCategory::values())],
            'quietFrom' => ['required_if:quiet,true', 'date_format:H:i'],
            'quietTo' => ['required_if:quiet,true', 'date_format:H:i', 'different:quietFrom'],
        ], [], ['quietFrom' => __('comms.settings_page.quiet_from'), 'quietTo' => __('comms.settings_page.quiet_to')]);

        $prefs = NotificationPreference::query()->firstOrNew(['user_id' => $user->id]);
        $prefs->forceFill([
            'categories' => array_values(array_unique($this->categories)),
            'quiet_from' => $this->quiet ? self::minutes($this->quietFrom) : null,
            'quiet_to' => $this->quiet ? self::minutes($this->quietTo) : null,
            'email_digest' => $this->emailDigest && $user->email !== null,
        ])->save();

        $this->status = __('comms.settings_page.saved');
    }

    /**
     * @param  array<string, mixed>  $subscription  PushSubscription.toJSON() from the browser
     */
    public function subscribe(array $subscription, ?string $label = null, string $encoding = 'aes128gcm'): void
    {
        /** @var User $user */
        $user = auth()->user();
        if (! VapidConfig::enabled()) {
            $this->addError('push', __('comms.push.unavailable'));

            return;
        }

        try {
            app(PushSubscriptionService::class)->subscribe($user, $subscription, $label, $encoding);
        } catch (ValidationException) {
            $this->addError('push', __('comms.push.subscribe_failed'));

            return;
        }

        // First time on: suggest the outage category (the reason most people want it), never everything — plus "Mans auto"
        // where the house uses "Paziņot auto īpašniekam" (a notice about the person's OWN car, PARK-024).
        $prefs = NotificationPreference::query()->firstOrNew(['user_id' => $user->id]);
        if (! $prefs->exists || $prefs->categories === []) {
            $suggested = [PushCategory::Outage->value];
            if (ParkingTools::enabled(CurrentBuilding::get(), 'owner_notice')) {
                $suggested[] = PushCategory::MyCar->value;
            }
            $prefs->forceFill(['categories' => $suggested])->save();
            $this->categories = $suggested;
        }

        $this->status = __('comms.push.on');
    }

    public function unsubscribe(string $endpoint): void
    {
        /** @var User $user */
        $user = auth()->user();
        app(PushSubscriptionService::class)->unsubscribe($user, $endpoint);
        $this->status = __('comms.push.off');
    }

    public function removeDevice(int $id): void
    {
        /** @var User $user */
        $user = auth()->user();
        app(PushSubscriptionService::class)->unsubscribeById($user, $id);
        $this->status = __('comms.push.device_removed');
    }

    public function render(): View
    {
        $building = CurrentBuilding::get();
        /** @var User $user */
        $user = auth()->user();

        return view('livewire.comms.notification-settings', [
            'building' => $building,
            'houseUsesPush' => $building->settings->moduleEnabled('push'),
            'serverReady' => VapidConfig::enabled(),
            'available' => HousePush::available($building),
            'vapidKey' => VapidConfig::publicKey(),
            'devices' => PushSubscription::query()->where('user_id', $user->id)->orderByDesc('updated_at')->get(['id', 'device_label', 'created_at', 'last_success_at']),
            'hasEmail' => $user->email !== null,
            // "Mans auto" only where the house uses owner notices (nothing else ever sends it).
            'allCategories' => array_values(array_filter(PushCategory::cases(),
                static fn (PushCategory $c): bool => $c !== PushCategory::MyCar || ParkingTools::enabled($building, 'owner_notice'))),
        ])->title(__('comms.settings_page.title'));
    }

    private static function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    private static function hhmm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
