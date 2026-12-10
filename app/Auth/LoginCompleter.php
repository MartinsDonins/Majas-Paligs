<?php

declare(strict_types=1);

namespace App\Auth;

use App\Enums\Locale;
use App\Http\Middleware\SetLocale;
use App\Livewire\Me\PasskeyOffer;
use App\Models\User;
use App\Services\Onboarding\JoinCompleter;
use App\Services\Onboarding\JoinState;
use App\Services\Roster\RosterLinker;
use App\Support\SafeReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Finishes any login (password, link, code, password-reset link, PIN, passkey): session fixation protection,
 * remember-me, last_login_at, the device language, completes a pending /join started before the e-mail was confirmed, then redirects (PIN change first if
 * required; otherwise the deep link the visitor originally opened, e.g. /b/{slug}/water from a notice e-mail).
 */
final class LoginCompleter
{
    public function __construct(
        private readonly JoinCompleter $joins,
        private readonly StepUpService $stepUp,
        private readonly TrustedDevices $trustedDevices,
    ) {}

    public function login(Request $request, User $user, bool $remember, string $method): RedirectResponse
    {
        $join = JoinState::pull($request);
        $intended = SafeReturn::path(session()->pull('url.intended'));

        Auth::guard('web')->login($user, $remember);
        session()->regenerate();
        PendingCodeStep::forgetLogin();
        SessionEpoch::sync($user);

        // What this login proved (ADR 0006): a passkey (user verification required) is a second factor, so no TOTP
        // prompt follows; an e-mail link / code is the same proof as an e-mail step-up code. The login time is the
        // first-factor proof for adding a FIRST passkey / authenticator (StepUpService::mayAddFactor).
        session()->put(StepUpService::LOGIN_KEY, ['user' => (int) $user->id, 'at' => now()->getTimestamp(), 'method' => $method]);
        // A password (ADR 0009) is a knowledge factor of the same weight as the e-mail code: it satisfies the `any` level
        // (section elders) but never `mfa` / `strong` — a password is not a second factor. For the MFA roles it counts
        // for nothing (StepUpService::mayAddFactor): they reach their panels through a passkey / TOTP / trusted device.
        if ($method === 'passkey') {
            $this->stepUp->markFresh($user, 'passkey');
        } elseif (str_starts_with($method, 'email')) {
            $this->stepUp->markFresh($user, 'email');
        } elseif ($method === 'password' && ! $this->stepUp->requiresMfa($user)) {
            $this->stepUp->markFresh($user, 'password');
        }

        // The language the visitor used on the login page wins (QA: RU chosen as a guest switched back to LV at the
        // moment of login, because SetLocale prefers users.locale over the device cookie).
        $deviceLocale = Locale::tryFrom((string) $request->cookie(SetLocale::COOKIE));
        if ($deviceLocale !== null && $deviceLocale !== $user->locale) {
            $user->forceFill(['locale' => $deviceLocale->value]);
            app()->setLocale($deviceLocale->value);
        }

        $verifiedNow = $user->email !== null && $user->email_verified_at === null && str_starts_with($method, 'email');
        if ($verifiedNow) {
            $user->forceFill(['email_verified_at' => now()]);
        }
        $user->forceFill(['last_login_at' => now()])->save();

        // AUTH-008: a login without a password, by an account that could have one → one calm "set a password" banner.
        PasswordNudge::afterLogin($user, $method);

        // Round 2: a freshly verified e-mail may link the person's roster contacts (approved memberships only).
        if ($verifiedNow) {
            app(RosterLinker::class)->afterEmailVerified($user);
        }

        if ($user->pin_must_change) {
            return redirect()->route('login.pin.new');
        }

        if ($join !== null && $join->role !== null) {
            $slug = $this->joins->complete($user, $join);

            if ($slug !== null) {
                return redirect()->route('building.home', ['building' => $slug])->with('status', 'joined');
            }
        }

        $target = $intended ?? route('home.redirect', absolute: false);

        // Administrators who signed in with a password, the e-mail or PIN are offered a passkey once per login: next time
        // one fingerprint / Face ID replaces the e-mail and the authenticator code. Not on a device they already trust
        // (ADR 0009: a password login on a trusted device asks for nothing else).
        if ($method !== 'passkey' && $this->stepUp->requiresMfa($user) && ! $user->hasPasskeys()
            && $this->trustedDevices->current($user, $request) === null) {
            session()->put(PasskeyOffer::NEXT, $target);

            return redirect()->route('me.passkey');
        }

        return redirect($target);
    }
}
