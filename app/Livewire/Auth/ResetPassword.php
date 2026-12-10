<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Auth\LoginCompleter;
use App\Auth\PasswordAuthService;
use App\Auth\PasswordResetService;
use App\Auth\RememberDefault;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /login/reset#t=TOKEN — "Jauna parole" (ADR 0009). Alpine (`fragmentAction`) reads the token from the URL fragment,
 * clears the address bar and passes it to open() as an ACTION ARGUMENT (never a public property / snapshot). A valid
 * link is remembered in the (server-side, encrypted) session only as its HMAC, so a validation error, a reload or the
 * LV/RU toggle keep the page usable. The link is used up only when a valid new password is saved; then the person is
 * signed in (opening the mail proved the address like a magic link does). Every invalid / used / expired link gets
 * the same answer.
 */
#[Layout('layouts::guest')]
final class ResetPassword extends Component
{
    private const SESSION_KEY = 'mp.password_reset';

    /** loading → ready | invalid */
    public string $state = 'loading';

    public bool $setup = false;

    public string $password = '';

    public string $password_confirmation = '';

    public bool $remember = true;

    public function mount(): void
    {
        $this->remember = RememberDefault::for(request());
    }

    public function open(PasswordResetService $resets, #[\SensitiveParameter] string $token = ''): void
    {
        if ($token !== '') {
            $row = $resets->find($token);
            if ($row === null) {
                session()->forget(self::SESSION_KEY);
                $this->state = 'invalid';

                return;
            }
            session()->put(self::SESSION_KEY, (string) $row->token_hash);
        }

        $user = $this->pendingUser($resets);
        $this->state = $user !== null ? 'ready' : 'invalid';
        $this->setup = $user !== null && ! $user->hasPassword();
    }

    public function save(PasswordResetService $resets, PasswordAuthService $passwords, LoginCompleter $completer): void
    {
        // The service validates (not $this->validate()), so the previous attempt's message is cleared here.
        $this->resetErrorBag();
        $password = $this->password;
        $confirmation = $this->password_confirmation;
        $this->password = '';
        $this->password_confirmation = '';

        $user = $this->pendingUser($resets);
        if ($user === null) {
            $this->state = 'invalid';

            return;
        }

        // Validate BEFORE the link is used up: a weak password must not burn it.
        $passwords->validateNew($user, $password, $confirmation);

        $hash = (string) session(self::SESSION_KEY, '');
        $owner = $resets->consume($hash);
        session()->forget(self::SESSION_KEY);

        if ($owner === null || (int) $owner->id !== (int) $user->id) {
            $this->state = 'invalid';

            return;
        }

        $passwords->set($owner, $password, 'reset');

        $response = $completer->login(request(), $owner->refresh(), $this->remember, 'email_reset');
        $this->redirect($response->getTargetUrl());
    }

    private function pendingUser(PasswordResetService $resets): ?User
    {
        $hash = session(self::SESSION_KEY);
        $row = is_string($hash) && $hash !== '' ? $resets->usable($hash) : null;

        if ($row === null || $row->user_id === null) {
            return null;
        }

        $user = User::query()->find($row->user_id);

        return $user !== null && ! $user->isTombstone() && $user->email !== null ? $user : null;
    }

    public function render(): View
    {
        return view('livewire.auth.reset-password')->title(__('auth.password.reset_title'));
    }
}
