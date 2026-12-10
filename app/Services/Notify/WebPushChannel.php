<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Jobs\SendUserPush;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Comms\Push\HousePush;
use App\Tenancy\CurrentBuilding;
use Carbon\CarbonImmutable;

/**
 * Web Push for ResidentNotifier (PARK-024): the same opt-in rules as the house messages (UI-006).
 *
 * Sends only when ALL hold: the message names a push category, the current house switched the `push` module on and
 * the server has VAPID keys (HousePush::available), the person has at least one browser subscription and ticked that
 * category on "Ziņas telefonā". Inside the person's quiet hours the push is delayed to their end, like SendHousePush.
 * The payload is the ResidentMessage's title / body / path / tag — rendered in the recipient's language, with no plate,
 * no reporter and no note (ResidentMessage contract). E-mail + in-app (MailAndDatabaseChannel) are not affected.
 */
final class WebPushChannel implements NotifierChannel
{
    public function send(User $recipient, ResidentMessage $message): void
    {
        $category = $message->pushCategory;
        $building = CurrentBuilding::find();
        if ($category === null || $building === null || ! HousePush::available($building)) {
            return;
        }

        if (! PushSubscription::query()->where('user_id', $recipient->id)->exists()) {
            return;
        }

        $prefs = NotificationPreference::for($recipient);
        if (! $prefs->wants($category)) {
            return;
        }

        $now = CarbonImmutable::now();
        $at = $prefs->deliverAt($now);
        $job = SendUserPush::dispatch((int) $recipient->id, $message->toPushArray())->afterCommit();
        if ($at->greaterThan($now)) {
            $job->delay($at);
        }
    }
}
