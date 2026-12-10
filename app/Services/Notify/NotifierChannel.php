<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Models\User;

/**
 * A delivery channel of ResidentNotifier (round 5). Implementations must not throw for a single unreachable recipient
 * (log / count instead) and must not add personal data to the message. Registered in config('majas.notify.channels').
 * Channels: MailAndDatabaseChannel (e-mail + in-app) and WebPushChannel (opt-in per ResidentMessage::$pushCategory).
 */
interface NotifierChannel
{
    public function send(User $recipient, ResidentMessage $message): void;
}
