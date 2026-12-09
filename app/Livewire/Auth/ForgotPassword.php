<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Auth\PasswordResetService;
use App\Support\Identifiers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Aizmirsu paroli" (/login/forgot, ADR 0009): always the same answer for known and unknown addresses. Shares the
 * mail budgets of the e-mail login (3 per address / 15 min, 10 per IP / h), so it is not a second mail channel.
 * The link is valid 60 minutes, once; opening it signs the person in after the new password is saved.
 */
#[Layout('layouts::guest')]
final class ForgotPassword extends Component
{
    public string $email = '';

    public bool $sent = false;

    public function send(PasswordResetService $resets): void
    {
        $this->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']], [
            'email.required' => __('auth.email.invalid'),
            'email.email' => __('auth.email.invalid'),
        ]);

        $email = mb_strtolower(trim($this->email));
        $key = 'magic-email:'.Identifiers::emailHmac($email);
        $ipKey = 'magic-ip:'.Identifiers::ipBucket((string) request()->ip());

        if (RateLimiter::tooManyAttempts($key, (int) config('majas.magic_link.per_email_15min', 3))
            || RateLimiter::tooManyAttempts($ipKey, (int) config('majas.magic_link.per_ip_hour', 10))) {
            $wait = max(RateLimiter::availableIn($key), RateLimiter::availableIn($ipKey));
            $this->addError('email', __('auth.email.cooldown', ['minutes' => max(1, (int) ceil($wait / 60))]));

            return;
        }

        RateLimiter::hit($key, 15 * 60);
        RateLimiter::hit($ipKey, 3600);

        $resets->request($email, request()->ip());

        $this->email = $email;
        $this->sent = true;
    }

    public function again(): void
    {
        $this->sent = false;
    }

    public function render(): View
    {
        return view('livewire.auth.forgot-password', ['minutes' => PasswordResetService::ttlMinutes()])
            ->title(__('auth.password.forgot_title'));
    }
}
