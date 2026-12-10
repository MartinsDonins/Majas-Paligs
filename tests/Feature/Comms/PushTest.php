<?php

declare(strict_types=1);

use App\Enums\MembershipStatus;
use App\Jobs\SendHousePush;
use App\Jobs\SendUserPush;
use App\Livewire\Comms\NotificationSettings;
use App\Models\Announcement;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\Push\HousePush;
use App\Services\Comms\Push\PushEndpointPolicy;
use App\Services\Comms\Push\PushMessage;
use App\Services\Comms\Push\PushResult;
use App\Services\Comms\Push\PushSubscriptionService;
use App\Services\Comms\Push\VapidConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * UI-006 — Web Push: opt-in per person and category, quiet hours, queue, no personal data in payloads, SSRF guard.
 */

beforeEach(function (): void {
    useVapid();
    $this->b = commsHouse('push-house');
    $this->admin = commsAdmin($this->b);
});

function commsOptIn(User $user, array $categories, ?int $quietFrom = null, ?int $quietTo = null): PushSubscription
{
    NotificationPreference::query()->updateOrCreate(['user_id' => $user->id], ['categories' => $categories, 'quiet_from' => $quietFrom, 'quiet_to' => $quietTo]);

    return app(PushSubscriptionService::class)->subscribe($user, fakeBrowserSubscription(), 'Android Chrome');
}

it('switches push off without valid VAPID keys or with the house module off — nothing crashes', function (): void {
    expect(HousePush::available($this->b))->toBeTrue();

    config(['webpush.vapid.private_key' => '']);
    expect(VapidConfig::enabled())->toBeFalse()->and(HousePush::available($this->b))->toBeFalse();

    useVapid();
    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['push' => false]])])->save();
    expect(HousePush::available($this->b->refresh()))->toBeFalse();
});

it('accepts only https endpoints of the known push services (SSRF guard)', function (string $endpoint, bool $ok): void {
    expect(PushEndpointPolicy::allowed($endpoint))->toBe($ok);
})->with([
    'FCM' => ['https://fcm.googleapis.com/fcm/send/abc', true],
    'Mozilla' => ['https://updates.push.services.mozilla.com/wpush/v2/abc', true],
    'Apple' => ['https://web.push.apple.com/abc', true],
    'Windows' => ['https://db5p.notify.windows.com/w/?token=abc', true],
    'http' => ['http://fcm.googleapis.com/fcm/send/abc', false],
    'internal' => ['https://redis:6379/abc', false],
    'metadata' => ['https://169.254.169.254/latest', false],
    'look-alike' => ['https://fcm.googleapis.com.evil.example/abc', false],
    'credentials' => ['https://user:pass@fcm.googleapis.com/abc', false],
    'port' => ['https://fcm.googleapis.com:8443/abc', false],
]);

it('stores a subscription encrypted, once per browser, and refuses malformed keys', function (): void {
    $user = makeUser();
    member($user, $this->b, 1);
    $json = fakeBrowserSubscription();

    $service = app(PushSubscriptionService::class);
    $service->subscribe($user, $json, 'Android Chrome');
    $service->subscribe($user, $json, 'Android Chrome');

    expect(PushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
    $raw = DB::table('push_subscriptions')->where('user_id', $user->id)->first();
    expect($raw->endpoint)->not->toContain('fcm.googleapis.com')->and($raw->auth_token)->not->toBe($json['keys']['auth']);

    expect(fn () => $service->subscribe($user, ['endpoint' => $json['endpoint'], 'keys' => ['p256dh' => 'short', 'auth' => $json['keys']['auth']]]))->toThrow(ValidationException::class)
        ->and(fn () => $service->subscribe($user, fakeBrowserSubscription('evil.example')))->toThrow(ValidationException::class);
});

it('fans out only to approved members of the scope who opted in to the category and have a browser', function (): void {
    Queue::fake();
    $wants = makeUser();
    member($wants, $this->b, 1);
    commsOptIn($wants, ['outage']);
    $otherCategory = makeUser();
    member($otherCategory, $this->b, 2);
    commsOptIn($otherCategory, ['polls']);
    $noBrowser = makeUser();
    member($noBrowser, $this->b, 3);
    NotificationPreference::query()->create(['user_id' => $noBrowser->id, 'categories' => ['outage']]);
    $pending = makeUser();
    member($pending, $this->b, 4, MembershipStatus::Pending);
    commsOptIn($pending, ['outage']);
    $otherStairwell = makeUser();
    member($otherStairwell, $this->b, 20);
    commsOptIn($otherStairwell, ['outage']);

    inBuilding($this->b, fn () => (new SendHousePush($this->b->id, 'outage', section($this->b, 1)->id, '/b/push-house/info/x', 'info-x'))->handle());

    Queue::assertPushed(SendUserPush::class, 1);
    Queue::assertPushed(SendUserPush::class, fn (SendUserPush $job): bool => $job->userId === $wants->id);
});

it('delays the message to the end of the person\'s quiet hours', function (): void {
    Queue::fake();
    $this->travelTo(now('Europe/Riga')->setTime(23, 30)->utc());
    $night = makeUser();
    member($night, $this->b, 5);
    commsOptIn($night, ['general'], 22 * 60, 7 * 60);

    inBuilding($this->b, fn () => (new SendHousePush($this->b->id, 'general', null, '/b/push-house/info', 'info'))->handle());

    Queue::assertPushed(SendUserPush::class, function (SendUserPush $job): bool {
        $delay = $job->delay instanceof DateTimeInterface ? CarbonImmutable::instance($job->delay) : null;

        return $delay !== null && $delay->setTimezone('Europe/Riga')->format('H:i') === '07:00';
    });
});

it('never puts staff text or personal data into the payload (every category, LV and RU)', function (string $locale): void {
    Queue::fake();
    $phone = syntheticPhone(42);
    $a = postAnnouncement($this->b, $this->admin, ['title_lv' => 'Persona Paraugs, tālr. '.$phone, 'title_ru' => 'Персона Образец, тел. '.$phone]);
    $people = [];
    foreach (['outage', 'meeting', 'parking', 'general', 'polls'] as $i => $category) {
        $u = makeUser("push-{$locale}-{$category}@example.test");
        $u->forceFill(['locale' => $locale])->save();
        member($u, $this->b, 6 + $i);
        commsOptIn($u, [$category]);
        $people[$category] = $u;
        inBuilding($this->b, fn () => (new SendHousePush($this->b->id, $category, null, '/b/push-house/info/'.$a->id, 'info-'.$a->id))->handle());
    }

    $payloads = [];
    Queue::assertPushed(SendUserPush::class, function (SendUserPush $job) use (&$payloads): bool {
        $payloads[] = $job->message;

        return true;
    });
    expect($payloads)->toHaveCount(5);

    foreach ($payloads as $payload) {
        $json = (new PushMessage(...array_values($payload)))->toJson();
        expect($json)->not->toContain('Paraugs')->not->toContain('Образец')->not->toContain(substr($phone, 4))
            ->not->toMatch('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[a-z]{2,}/')
            ->not->toMatch('/\b[A-Z]{2}\d{3,4}\b/')
            ->and($payload['title'])->toBe($this->b->name)
            ->and($payload['path'])->toStartWith('/b/push-house/');
    }
})->with(['lv', 'ru']);

it('delivers to every browser of the person, deletes gone subscriptions and counts failures', function (): void {
    $user = makeUser();
    member($user, $this->b, 11);
    commsOptIn($user, ['general']);
    $message = new PushMessage('Testa iela', 'Jauns mājas paziņojums', '/b/push-house/info', 'info');

    $fake = fakePushSender(PushResult::Delivered);
    (new SendUserPush($user->id, $message->toArray()))->handle($fake);
    expect($fake->sent)->toHaveCount(1)
        ->and(PushSubscription::query()->where('user_id', $user->id)->first()->last_success_at)->not->toBeNull();

    $failing = fakePushSender(PushResult::Failed);
    (new SendUserPush($user->id, $message->toArray()))->handle($failing);
    expect(PushSubscription::query()->where('user_id', $user->id)->first()->failures)->toBe(1);

    $gone = fakePushSender(PushResult::Gone);
    (new SendUserPush($user->id, $message->toArray()))->handle($gone);
    expect(PushSubscription::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('pushes an announcement once at publication, never again on edit, and only if asked', function (): void {
    Queue::fake();
    postAnnouncement($this->b, $this->admin, ['push' => false]);
    Queue::assertNothingPushed();

    $a = postAnnouncement($this->b, $this->admin, ['push' => true]);
    Queue::assertPushed(SendHousePush::class, 1);

    inBuilding($this->b, fn () => app(AnnouncementService::class)->save($this->admin, [
        'category' => 'outage', 'section_id' => null, 'title_lv' => 'Labots', 'title_ru' => 'Исправлено',
        'body_lv' => 'Teksts', 'body_ru' => 'Текст', 'push' => true,
    ], Announcement::query()->findOrFail($a->id)));
    Queue::assertPushed(SendHousePush::class, 1);
});

it('pushes a scheduled announcement when its time comes (comms:maintain)', function (): void {
    Queue::fake();
    $a = postAnnouncement($this->b, $this->admin, ['push' => true, 'published_at' => now('Europe/Riga')->addHour()->format('Y-m-d H:i:s')]);
    Queue::assertNothingPushed();

    $this->travel(61)->minutes();
    $this->artisan('comms:maintain')->assertSuccessful();
    $this->artisan('comms:maintain')->assertSuccessful();

    Queue::assertPushed(SendHousePush::class, 1);
    expect(inBuilding($this->b, fn () => Announcement::query()->find($a->id)->pushed_at))->not->toBeNull();
});

it('saves categories, quiet hours and the digest choice; the subscription travels as an action argument', function (): void {
    $user = makeUser();
    member($user, $this->b, 12);

    $component = inBuilding($this->b, fn () => Livewire::actingAs($user)->test(NotificationSettings::class)
        ->call('subscribe', fakeBrowserSubscription(), 'Android Chrome', 'aes128gcm')
        ->assertSet('categories', ['outage'])
        ->set('categories', ['outage', 'polls'])
        ->set('quiet', true)
        ->set('quietFrom', '22:00')
        ->set('quietTo', '07:30')
        ->set('emailDigest', true)
        ->call('save')
        ->assertHasNoErrors());

    expect(json_encode($component->snapshot))->not->toContain('fcm.googleapis.com');
    $prefs = NotificationPreference::query()->find($user->id);
    expect($prefs->categories)->toBe(['outage', 'polls'])
        ->and($prefs->quiet_from)->toBe(22 * 60)->and($prefs->quiet_to)->toBe(7 * 60 + 30)
        ->and($prefs->email_digest)->toBeTrue()
        ->and(PushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('shows the settings page with the house-off / server-off explanations', function (): void {
    $user = makeUser();
    member($user, $this->b, 13);
    $this->actingAs($user)->get('/b/push-house/notifications')->assertOk()->assertSee('data-vapid-key', false);

    config(['webpush.vapid.public_key' => '']);
    $this->actingAs($user)->get('/b/push-house/notifications')->assertOk()->assertSee('data-testid="push-server-off"', false);

    $this->b->forceFill(['settings' => $this->b->settings->with(['modules' => ['push' => false]])])->save();
    $this->actingAs($user)->get('/b/push-house/notifications')->assertOk()->assertSee('data-testid="push-house-off"', false);
});
