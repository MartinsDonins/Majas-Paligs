<?php

declare(strict_types=1);

namespace App\Services\Comms\Push;

use App\Models\PushSubscription;

/**
 * Sends one encrypted Web Push message to one subscription (WebPushSender in production, a fake in tests).
 */
interface PushSender
{
    public function send(PushSubscription $subscription, PushMessage $message): PushResult;
}
