<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Auth\LoginCompleter;
use App\Auth\MagicLinkService;
use App\Auth\PendingCodeStep;
use App\Auth\RememberDefault;
use App\Livewire\Concerns\AssertsPasskey;
use App\Models\Passkey;
use App\Models\User;
use App\Support\Identifiers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Ieiet ar e-pastu" (AUTH-001): always the same response for known and unknown addresses; throttled
 * 3/15 min per e-mail and 10/h per IP. The mail carries the link (fragment token) and a 6-digit code.
 *
 * "Ieiet ar pirkstu / Face ID" (ADR 0006): a passkey button plus conditional UI (the phone offers its passkey in the
 * e-mail field's autofill). A passkey login is MFA — no authenticator code afterwards.
 */
#[Layout('layouts::guest')]
final class EmailLogin extends Component
{
    use AssertsPasskey;

    public string $email = '';

    public bool $remember = true;

    public bool $sent = false;

    public function mount(): void
    {
        $this->remember = RememberDefault::for(request());
        $this->email = (string) session('login_email', '');
        $this->sent = in_array(session('status'), ['code_invalid'], true) && $this->email !== '';

        // A code is already on its way (e.g. the page was reloaded by the LV/RU toggle): stay on the code step.
        $pending = PendingCodeStep::login();
        if (! $this->sent && $pending !== null) {
            $this->email = $pending['email'];
            $this->remember = $pending['remember'];
            $this->sent = true;
        }
    }

    public function send(MagicLinkService $magic): void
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

        $magic->request($email, request()->ip());

        $this->email = $email;
        $this->sent = true;
        PendingCodeStep::rememberLogin($email, $this->remember);
    }

    protected function passkeyUser(): null
    {
        return null;
    }

    protected function passkeyVerified(Passkey $passkey, User $owner): void
    {
        $response = app(LoginCompleter::class)->login(request(), $owner, $this->remember, 'passkey');

        $this->redirect($response->getTargetUrl());
    }

    public function again(): void
    {
        PendingCodeStep::forgetLogin();
        $this->sent = false;
    }

    public function render(): View
    {
        return view('livewire.auth.email-login')->title(__('auth.login'));
    }
}
