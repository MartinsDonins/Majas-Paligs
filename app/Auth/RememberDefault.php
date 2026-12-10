<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Http\Request;

/**
 * The default of "Atcerēties šo telefonu" on every way in (UI-013 / R5, DESIGN-SYSTEM §6.1, docs/SECURITY.md
 * "Sessions"): ticked on a phone or tablet (the resident's own device — the app is phone-first and a remembered phone
 * spares a senior the e-mail or PIN every week), NOT ticked on a computer or an unknown device, which is more often
 * shared (family PC, library, office). The person can always change it; the choice they made wins over this default
 * (e.g. a remembered pending e-mail code step).
 *
 * Decided on the server from the request itself, so the native POST forms and the Livewire forms agree and the page
 * renders the right state without JavaScript: the `Sec-CH-UA-Mobile` low-entropy client hint (Chromium sends it on
 * every request) or a phone / tablet User-Agent token. iPadOS Safari presents itself as a Mac, so an iPad starts
 * unticked — the safe side.
 */
final class RememberDefault
{
    private const MOBILE_UA = '/\b(Mobile|Android|iPhone|iPad|iPod|Windows Phone|Opera Mini|IEMobile|webOS|BlackBerry|KaiOS)\b/i';

    public static function isHandheld(Request $request): bool
    {
        $hint = $request->headers->get('Sec-CH-UA-Mobile');
        if ($hint === '?1') {
            return true;
        }
        if ($hint === '?0') {
            return false;
        }

        return preg_match(self::MOBILE_UA, (string) $request->userAgent()) === 1;
    }

    /**
     * Ticked by default on a phone / tablet only.
     */
    public static function for(Request $request): bool
    {
        return self::isHandheld($request);
    }

    /**
     * "Atcerēties šo telefonu" on a phone / tablet, "Atcerēties šo datoru" on a computer.
     */
    public static function label(Request $request): string
    {
        return self::isHandheld($request) ? __('auth.remember') : __('auth.remember_computer');
    }
}
