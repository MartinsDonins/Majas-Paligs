<?php

declare(strict_types=1);

use App\Gdpr\AccountEraser;
use App\Gdpr\GdprExporter;
use App\Models\AnnouncementRead;
use App\Models\NotificationPreference;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\PushSubscription;
use App\Services\Comms\AnnouncementService;
use App\Services\Comms\PollService;
use App\Services\Comms\Push\PushSubscriptionService;

/*
 * Round 5 personal data in the self-service export and in account erasure (SEC-002 / GDPR Art. 15 + 17).
 */

it('exports and erases read receipts, poll answers, push devices and preferences', function (): void {
    useVapid();
    $b = commsHouse('gdpr-comms');
    $admin = commsAdmin($b);
    $user = makeUser('gdpr-comms@example.test');
    member($user, $b, 2);

    $a = postAnnouncement($b, $admin);
    inBuilding($b, fn () => app(AnnouncementService::class)->markRead($user, $a));
    $poll = makePoll($b, $admin);
    $option = inBuilding($b, fn () => PollOption::query()->where('poll_id', $poll->id)->orderBy('position')->value('id'));
    inBuilding($b, fn () => app(PollService::class)->vote($user, $poll, (int) $option));
    app(PushSubscriptionService::class)->subscribe($user, fakeBrowserSubscription(), 'Android Chrome');
    NotificationPreference::query()->create(['user_id' => $user->id, 'categories' => ['outage'], 'quiet_from' => 1320, 'quiet_to' => 420]);

    $export = app(GdprExporter::class, ['exportId' => 'x'])->collect($user);
    $house = $export['buildings'][0];
    expect($house['announcements_opened'])->toHaveCount(1)
        ->and($house['announcements_opened'][0]['announcement'])->toBe('Ūdens atslēgums otrdien')
        ->and($house['poll_answers'][0]['answer'])->toBe('Jā')
        ->and($export['account']['push_devices'][0]['device'])->toBe('Android Chrome')
        ->and($export['account']['notification_preferences']['quiet_hours'])->toBe('22:00–07:00')
        ->and(json_encode($export))->not->toContain('fcm.googleapis.com');

    app(AccountEraser::class)->erase($user);

    expect(PushSubscription::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(NotificationPreference::query()->find($user->id))->toBeNull()
        ->and(inBuilding($b, fn () => AnnouncementRead::query()->where('user_id', $user->id)->exists()))->toBeFalse();
    $vote = inBuilding($b, fn () => PollVote::query()->where('poll_id', $poll->id)->first());
    expect($vote)->not->toBeNull()->and($vote->voted_by_user_id)->toBeNull();
});
