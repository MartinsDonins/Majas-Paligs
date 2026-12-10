<?php

declare(strict_types=1);

use App\Models\NotificationPreference;
use App\Notifications\CommsDigest;
use Illuminate\Support\Facades\Notification;

/*
 * UI-006 optional e-mail digest (comms:digest): only people who asked for it, only verified addresses, only when
 * something is new, once per day's content.
 */

it('mails a digest only to verified members who asked for it, and only when there is news', function (): void {
    Notification::fake();
    $b = commsHouse('digest-house');
    $admin = commsAdmin($b);

    $wants = makeUser('digest-wants@example.test');
    member($wants, $b, 1);
    NotificationPreference::query()->create(['user_id' => $wants->id, 'categories' => [], 'email_digest' => true]);
    $unverified = makeUser('digest-unverified@example.test');
    $unverified->forceFill(['email_verified_at' => null])->save();
    member($unverified, $b, 2);
    NotificationPreference::query()->create(['user_id' => $unverified->id, 'categories' => [], 'email_digest' => true]);
    $notAsked = makeUser('digest-no@example.test');
    member($notAsked, $b, 3);

    $this->artisan('comms:digest')->assertSuccessful();
    Notification::assertNothingSent();

    postAnnouncement($b, $admin);
    $this->artisan('comms:digest')->assertSuccessful();

    Notification::assertSentTo($wants, CommsDigest::class, fn (CommsDigest $n): bool => $n->houses[0]['announcements'] === ['Ūdens atslēgums otrdien']);
    Notification::assertNotSentTo($unverified, CommsDigest::class);
    Notification::assertNotSentTo($notAsked, CommsDigest::class);

    // The same news is not mailed twice.
    $this->artisan('comms:digest')->assertSuccessful();
    Notification::assertSentToTimes($wants, CommsDigest::class, 1);
});
