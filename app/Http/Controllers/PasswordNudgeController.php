<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\PasswordNudge;
use App\Models\User;
use App\Support\SafeReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /me/password-nudge/dismiss — "Nerādīt vairs" on the AUTH-008 banner. A plain CSRF-protected POST form (works
 * without JavaScript, nothing inline for the CSP); returns to the same page.
 */
final class PasswordNudgeController
{
    public function dismiss(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        PasswordNudge::dismiss($user);

        return redirect(SafeReturn::path($request->input('return')) ?? route('home.redirect', absolute: false));
    }
}
