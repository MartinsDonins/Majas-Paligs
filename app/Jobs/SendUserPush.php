<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PushSubscription;
use App\Services\Comms\Push\PushMessage;
use App\Services\Comms\Push\PushResult;
use App\Services\Comms\Push\PushSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Deliver one prepared message to every browser of one person (platform account data, no building context).
 * 404 / 410 → the subscription is deleted; 10 failures in a row → deleted. Only the result enum is kept.
 */
final class SendUserPush implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array{title: string, body: string, path: string, tag: string}  $message
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $message,
    ) {}

    public function handle(PushSender $sender): void
    {
        $message = PushMessage::fromArray($this->message);

        foreach (PushSubscription::query()->where('user_id', $this->userId)->orderBy('id')->get() as $subscription) {
            $result = $sender->send($subscription, $message);

            match ($result) {
                PushResult::Delivered => $subscription->forceFill(['failures' => 0, 'last_success_at' => now()])->save(),
                PushResult::Gone => $subscription->delete(),
                PushResult::Failed => $subscription->failures >= 9
                    ? $subscription->delete()
                    : $subscription->forceFill(['failures' => $subscription->failures + 1])->save(),
            };
        }
    }
}
