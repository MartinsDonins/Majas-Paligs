<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Auth\LoginCompleter;
use App\Auth\RememberDefault;
use App\Livewire\Concerns\AssertsPasskey;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Ieiet" (/login, ADR 0009, AUTH-007): e-mail + password first. The form is a native POST to /login/password
 * (LoginController::password) — password managers fill and save it, it works without JavaScript, and the password is
 * never a Livewire property / snapshot. Clearly secondary under "Citi veidi": the e-mail code (/login/email), the
 * apartment code + PIN from the mailbox letter (/login/pin) and a passkey ("Ieiet ar pirkstu / Face ID", which also
 * appears in the e-mail field's autofill). The invite code (/join) stays as it is.
 */
#[Layout('layouts::guest')]
final class Login extends Component
{
    use AssertsPasskey;

    public string $email = '';

    public bool $remember = true;

    public function mount(): void
    {
        $this->remember = RememberDefault::for(request());
        $this->email = (string) session('login_email', '');
        if (session()->has('login_remember')) {
            $this->remember = (bool) session('login_remember');
        }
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

    public function render(): View
    {
        return view('livewire.auth.login')->title(__('auth.login'));
    }
}
