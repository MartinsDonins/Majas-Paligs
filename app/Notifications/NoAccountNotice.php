<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Ar šo e-pastu vēl nevar ieiet" (R5, UI-013 f): the e-mail login was asked for an address that has no account.
 * Owner report: a new neighbour typed her e-mail into "Ieiet ar e-pastu", the screen said "we sent a link" and nothing
 * came. The SCREEN stays identical for every address (no account enumeration — whoever types the address learns
 * nothing); only the mailbox, i.e. the person who owns the address, learns there is no account yet and how to join
 * with the code from the mailbox letter. It carries no link that signs anyone in, no code and no house or apartment.
 * Sent through the same synchronous path as MagicLoginLink, so known and unknown addresses also cost the same time,
 * and under the same budgets (3 per address / 15 min, 10 per IP / h).
 */
final class NoAccountNotice extends Notification
{
    use Queueable;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('mail.no_account.subject'))
            ->greeting(__('mail.login.greeting'))
            ->line(__('mail.no_account.intro'))
            ->line(__('mail.no_account.join'))
            ->action(__('mail.no_account.button'), url('/join'))
            ->line(__('mail.no_account.other_way'))
            ->line(__('mail.login.ignore'))
            ->salutation(__('mail.salutation'));
    }
}
