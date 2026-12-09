<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\LoginCompleter;
use App\Auth\MagicLinkService;
use App\Auth\PasswordAuthService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * E-mail + password login (ADR 0009, AUTH-007), magic-link confirm page + POST, 6-digit code login and logout
 * (MVP-SPEC A.6, AUTH-001).
 * GET /login/confirm never changes state; the token arrives in the URL fragment and is copied into the POST
 * body by Alpine, then cleared from the address bar.
 */
final class LoginController
{
    public function __construct(
        private readonly MagicLinkService $magic,
        private readonly LoginCompleter $completer,
        private readonly PasswordAuthService $passwords,
    ) {}

    /**
     * POST /login/password — a native form (password managers, works without JavaScript; the password is never a
     * Livewire property). Every failure kind gets the same answer; only the device / IP counter may show the calm
     * cooldown message. The e-mail typed is kept for the next try, the password never is.
     */
    public function password(Request $request): RedirectResponse
    {
        $email = mb_substr(trim((string) $request->input('email', '')), 0, 254);
        $password = (string) $request->input('password', '');
        $back = redirect()->route('login')->with('login_email', $email)->with('login_remember', $request->boolean('remember'));

        if ($email === '' || $password === '') {
            return $back->withErrors(['password' => __('auth.password.failed')]);
        }

        $result = $this->passwords->attempt($email, $password, (string) $request->ip());

        if ($result->status === 'cooldown') {
            return $back->withErrors(['password' => __('auth.password.cooldown', ['minutes' => $this->passwords->cooldownMinutes((string) $request->ip())])]);
        }

        if (! $result->ok() || $result->user === null) {
            return $back->withErrors(['password' => __('auth.password.failed')]);
        }

        // The form always sends remember=0 before the checkbox (a shared computer must not get the 180-day cookie
        // by accident); a missing field means "do not remember".
        return $this->completer->login($request, $result->user, remember: $request->boolean('remember'), method: 'password');
    }

    public function confirmPage(): View
    {
        return view('auth.confirm');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $token = (string) $request->input('t', '');
        $user = $this->magic->consumeToken($token);

        if ($user === null) {
            return redirect()->route('login.email')->with('status', 'link_invalid');
        }

        // The form always sends remember=0 before the checkbox; a missing field means "do not remember" (a shared
        // phone must never get the 180-day cookie by default).
        return $this->completer->login($request, $user, remember: $request->boolean('remember'), method: 'email_link');
    }

    public function code(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'code' => ['required', 'string', 'max:12'],
        ]);

        $user = $this->magic->consumeCode((string) $data['email'], (string) $data['code']);

        if ($user === null) {
            return redirect()->route('login.email')
                ->with('status', 'code_invalid')
                ->with('login_email', (string) $data['email'])
                ->withErrors(['code' => __('auth.email.code_invalid')]);
        }

        return $this->completer->login($request, $user, remember: $request->boolean('remember', true), method: 'email_code');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('landing');
    }
}
