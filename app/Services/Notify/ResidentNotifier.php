<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one message to residents through every configured channel (round 5, PARK-020; config majas.notify.channels).
 * The message is built PER RECIPIENT, in that person's language, by the caller's closure. Tombstones are skipped. A
 * failing channel never stops the others or the caller's flow (it is logged by exception class only).
 */
final class ResidentNotifier
{
    /**
     * @param  iterable<User>  $recipients
     * @param  Closure(User): ResidentMessage  $build
     * @return int how many people were notified
     */
    public function notify(iterable $recipients, Closure $build): int
    {
        $channels = $this->channels();
        $sent = 0;

        foreach ($recipients as $user) {
            if ($user->isTombstone()) {
                continue;
            }

            $message = $build($user);
            foreach ($channels as $channel) {
                try {
                    $channel->send($user, $message);
                } catch (Throwable $e) {
                    Log::warning('resident-notifier: channel failed', ['channel' => $channel::class, 'exception' => $e::class]);
                }
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * @return list<NotifierChannel>
     */
    private function channels(): array
    {
        $out = [];
        foreach ((array) config('majas.notify.channels', [MailAndDatabaseChannel::class]) as $class) {
            $channel = app((string) $class);
            if ($channel instanceof NotifierChannel) {
                $out[] = $channel;
            }
        }

        return $out;
    }
}
