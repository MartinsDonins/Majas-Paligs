<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Models\User;
use App\Notifications\ResidentNotice;

/**
 * Default channel: e-mail (only to a verified address) + the `notifications` table (in-app record; people who sign in
 * with an apartment code + PIN have no e-mail).
 */
final class MailAndDatabaseChannel implements NotifierChannel
{
    public function send(User $recipient, ResidentMessage $message): void
    {
        $recipient->notify(new ResidentNotice($message));
    }
}
