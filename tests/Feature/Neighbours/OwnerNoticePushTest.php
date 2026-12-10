<?php

declare(strict_types=1);

use App\Enums\ParkingReportCategory;
use App\Enums\PushCategory;
use App\Jobs\SendUserPush;
use App\Livewire\Comms\NotificationSettings;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\Push\PushSubscriptionService;
use App\Services\Parking\OwnerNoticeService;
use App\Services\Parking\ParkingReportResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
 * PARK-024 — "Paziņot auto īpašniekam" also reaches the owner's phone by Web Push (WebPushChannel in
 * majas.notify.channels), under the same rules as the house messages (UI-006): the house switched push on, the
 * server has VAPID keys, the person has a browser subscription and ticked "Mans auto"; quiet hours delay it. The
 * payload is the notice's title / body / path — never the plate, the note or who sent it. Synthetic plates only.
 */
beforeEach(function (): void {
    Notification::fake();
    Queue::fake();
    useVapid();
    $this->b = neighbourFeatures(parkingHouse('push-notice'), ['owner_notice']);
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['push' => true]])])->save();
    $this->b->refresh();
    $this->officer = parkingOfficer($this->b, 'officer@example.test');
    permittedVehicle($this->b, 5, 'AB1234', $this->officer);
    $this->owner = parkingResident($this->b, 5);
    $this->reporter = parkingResident($this->b, 1);
});

function carPushOptIn(User $user, array $categories = ['my_car'], ?int $quietFrom = null, ?int $quietTo = null): void
{
    NotificationPreference::query()->updateOrCreate(['user_id' => $user->id], ['categories' => $categories, 'quiet_from' => $quietFrom, 'quiet_to' => $quietTo]);
    app(PushSubscriptionService::class)->subscribe($user, fakeBrowserSubscription(), 'Android Chrome');
}

function carNotice($test, string $plate = 'AB1234', ParkingReportCategory $reason = ParkingReportCategory::Alarm, ?string $note = null): ParkingReportResult
{
    return inBuilding($test->b, fn () => app(OwnerNoticeService::class)->notify($test->reporter, apartment($test->b, 1), $plate, $reason, $note));
}

it('pushes the notice to an owner who ticked "Mans auto" — reason, time and house only', function (): void {
    carPushOptIn($this->owner);
    $partner = parkingResident($this->b, 5);
    carPushOptIn($partner, ['outage']);       // a browser, but not this category

    expect(carNotice($this, 'ab 1234', ParkingReportCategory::Alarm, 'Skan jau 20 minūtes')->status)->toBe(ParkingReportResult::SENT);

    Queue::assertPushed(SendUserPush::class, 1);
    Queue::assertPushed(SendUserPush::class, function (SendUserPush $job): bool {
        $text = json_encode($job->message, JSON_UNESCAPED_UNICODE);

        return $job->userId === $this->owner->id
            && str_contains($text, ParkingReportCategory::Alarm->label('lv'))
            && str_contains($text, $this->b->name)
            && $job->message['path'] === '/b/push-notice/parking/mine'
            && $job->message['tag'] === 'parking-notice'
            && ! str_contains($text, 'AB1234') && ! str_contains($text, 'AB 1234')
            && ! str_contains($text, 'Skan jau')                       // the note is staff-only
            && ! str_contains($text, (string) $this->reporter->email);
    });
});

it('sends no push while the house has push off, the server has no VAPID keys or the owner has no browser', function (string $case): void {
    carPushOptIn($this->owner);

    match ($case) {
        'house push off' => $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['push' => false]])])->save(),
        'no vapid' => config(['webpush.vapid.private_key' => '']),
        'no browser' => PushSubscription::query()->where('user_id', $this->owner->id)->delete(),
    };

    expect(carNotice($this)->status)->toBe(ParkingReportResult::SENT);
    Queue::assertNotPushed(SendUserPush::class);
})->with(['house push off', 'no vapid', 'no browser']);

it('sends nothing to the reporter or for a car that is not registered here', function (): void {
    carPushOptIn($this->owner);
    carPushOptIn($this->reporter);

    expect(carNotice($this, 'XY9876')->status)->toBe(ParkingReportResult::NOT_REGISTERED);
    Queue::assertNotPushed(SendUserPush::class);
});

it('delays the push to the end of the owner\'s quiet hours', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 23:30', 'Europe/Riga'));
    carPushOptIn($this->owner, ['my_car'], 22 * 60, 7 * 60);

    carNotice($this);

    Queue::assertPushed(SendUserPush::class, function (SendUserPush $job): bool {
        return $job->userId === $this->owner->id
            && $job->delay instanceof DateTimeInterface
            && CarbonImmutable::instance($job->delay)->setTimezone('Europe/Riga')->format('Y-m-d H:i') === '2026-12-11 07:00';
    });
});

it('offers "Mans auto" on "Ziņas telefonā" only where owner notices are on, and suggests it on the first phone', function (): void {
    $user = parkingResident($this->b, 7);

    inBuilding($this->b, fn () => Livewire::actingAs($user)->test(NotificationSettings::class)
        ->assertSeeHtml('data-testid="cat-my_car"')
        ->call('subscribe', fakeBrowserSubscription(), 'Android Chrome', 'aes128gcm')
        ->assertSet('categories', [PushCategory::Outage->value, PushCategory::MyCar->value]));

    $off = neighbourFeatures(parkingHouse('push-notice-off'), []);
    $off->forceFill(['settings' => $off->settings->with(['modules' => ['push' => true]])])->save();
    $other = parkingResident($off->refresh(), 3);
    inBuilding($off, fn () => Livewire::actingAs($other)->test(NotificationSettings::class)
        ->assertDontSeeHtml('data-testid="cat-my_car"')
        ->call('subscribe', fakeBrowserSubscription(), 'Android Chrome', 'aes128gcm')
        ->assertSet('categories', [PushCategory::Outage->value]));
});
