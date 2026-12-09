<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Auth\PasswordResetService;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Paroles atjaunošana" / "Iestatiet paroli" (ADR 0009): the link carries the token in the URL FRAGMENT
 * (`/login/reset#t=…`, never a query or path), single use, 60 minutes. `$setup` = the first password of an account
 * created by `majas:platform-admin` / sent by support (`majas:password-link`) — only the wording differs.
 */
final class PasswordResetLink extends Notification
{
    use Queueable;

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        public readonly bool $setup = false,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(): string
    {
        return url('/login/reset').'#t='.$this->token;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $kind = $this->setup ? 'setup' : 'reset';

        return (new MailMessage)
            ->subject(__('mail.password.'.$kind.'.subject'))
            ->greeting(__('mail.login.greeting'))
            ->line(__('mail.password.'.$kind.'.intro'))
            ->action(__('mail.password.'.$kind.'.button'), $this->url())
            ->line(__('mail.password.expires', ['minutes' => PasswordResetService::ttlMinutes()]))
            ->line(__('mail.password.ignore'))
            ->salutation(__('mail.salutation'));
    }
}
