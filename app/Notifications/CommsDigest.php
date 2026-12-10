<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Optional daily e-mail digest (UI-006): what was published on the house board and what is coming up in the
 * calendar, per house, in the recipient's language. Only house texts written by staff (no resident data).
 */
final class CommsDigest extends Notification
{
    use Queueable;

    /**
     * @param  list<array{house: string, url: string, announcements: list<string>, events: list<string>, polls: int}>  $houses
     */
    public function __construct(public readonly array $houses) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(__('comms.digest.subject'));

        foreach ($this->houses as $house) {
            $mail->line('**'.$house['house'].'**');
            foreach ($house['announcements'] as $title) {
                $mail->line('• '.__('comms.digest.announcement', ['title' => $title]));
            }
            foreach ($house['events'] as $event) {
                $mail->line('• '.$event);
            }
            if ($house['polls'] > 0) {
                $mail->line('• '.trans_choice('comms.digest.polls', $house['polls'], ['count' => $house['polls']]));
            }
            $mail->action(__('comms.digest.open'), $house['url']);
        }

        return $mail->line(__('comms.digest.footer'))->salutation(__('mail.salutation'));
    }
}
