<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Services\Notify\ResidentMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A ResidentMessage as mail + database notification (round 5, MailAndDatabaseChannel). The message was rendered in the
 * recipient's language and carries no personal data (no plate, no reporter, no apartment number).
 */
final class ResidentNotice extends Notification
{
    use Queueable;

    public function __construct(public readonly ResidentMessage $message) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (isset($notifiable->email) && isset($notifiable->email_verified_at)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->message->title)
            ->line($this->message->body);

        if ($this->message->line !== null) {
            $mail->line($this->message->line);
        }

        return $mail->action(__('neighbours.mail.open'), url($this->message->path))->salutation(__('mail.salutation'));
    }

    /**
     * @return array{title: string, body: string, path: string, tag: string}
     */
    public function toArray(object $notifiable): array
    {
        return $this->message->toPushArray();
    }
}
