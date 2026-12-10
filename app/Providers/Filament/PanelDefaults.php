<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\InitialsAvatarProvider;
use App\Http\Middleware\EnsurePinChanged;
use App\Http\Middleware\EnsureSessionEpoch;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\SessionLifetime;
use App\Http\Middleware\SetLocale;
use App\Models\Building;
use App\Support\ViewSwitch;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Shared configuration of both Filament panels (both under /admin, ROUND2-SPEC §1): our session/CSRF stack (no XSRF-TOKEN cookie), LV/RU locale (with
 * an LV/RU switch in the top bar), petrol palette and Inter from the shared theme (tokens.css), no global search, no
 * Filament login (users sign in through the resident app: magic link / PIN; panels then require step-up), local
 * initials avatars and a relative favicon (CSP: img-src 'self' data: blob:).
 */
final class PanelDefaults
{
    /** tokens.css --color-primary-50…700 plus derived steps; 600 (#0e6169) carries white text at 7:1. */
    private const PETROL = [
        50 => '#eef7f7',
        100 => '#d7eeef',
        200 => '#b3dee1',
        300 => '#84c6cb',
        400 => '#4ea6ae',
        500 => '#13808a',
        600 => '#0e6169',
        700 => '#0b4f55',
        800 => '#0a4247',
        900 => '#08373b',
        950 => '#042326',
    ];

    public static function apply(Panel $panel): Panel
    {
        return $panel
            // "Mājas Palīgs · Administrēšana"; the brand link goes to the /admin chooser (ROUND2-SPEC §1.1).
            ->brandName(static fn (): string => __('admin.brand'))
            // Relative: asset() runs at panel registration, before the forwarded https scheme is known, and produced
            // an http:// URL that CSP blocked on every page.
            ->favicon('/icons/icon.svg')
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // "Iedzīvotāja skats | Admin skats" (FIRSTRUN-001) before LV/RU — same toggle as the resident top bar.
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, static fn (): View => view('filament.view-switch'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, static fn (): View => view('filament.language-switch'))
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, static fn (): View => view('filament.session-expired'))
            // Passkeys, trusted devices and the authenticator app live in the resident shell (/me/security).
            ->userMenuItems([
                Action::make('residentApp')
                    ->label(static fn (): string => __('admin.entry.back_to_app'))
                    ->icon(Heroicon::OutlinedHome)
                    // Through the view switch: remembers "Iedzīvotāja skats" and keeps the house (FIRSTRUN-001).
                    ->url(static fn (): string => ViewSwitch::url(ViewSwitch::RESIDENT, ($t = Filament::getTenant()) instanceof Building ? $t : null)),
                Action::make('security')
                    ->label(static fn (): string => __('me.security.link'))
                    ->icon(Heroicon::OutlinedFingerPrint)
                    ->url(static fn (): string => route('me.security')),
            ])
            ->colors([
                // R5 (UI-013): the brand petrol as real shades. generatePalette() keeps only the hue and gave a vivid
                // cyan 600 (buttons cyan with dark text) — not the resident app's petrol (DESIGN-SYSTEM §2.1, §6.10).
                'primary' => self::PETROL,
                'gray' => Color::Stone,
                'danger' => Color::generatePalette('#B42318'),
                'warning' => Color::generatePalette('#A15C00'),
                'success' => Color::generatePalette('#1E7A46'),
                'info' => self::PETROL,
            ])
            ->font('Inter Variable', provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/theme.css')
            ->globalSearch(false)
            // R4 (owner 2026-12-09 "normāls admin interfeiss — pilnekrāna režīmā"): tables use the whole screen at
            // 1280–1920 px; the sidebar collapses to icons on a desktop and is a drawer below 1024 px (tablets, phones).
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('17rem')
            ->collapsedSidebarWidth('4.5rem')
            ->unsavedChangesAlerts()
            ->homeUrl(static fn (): string => route('admin.entry'))
            ->middleware([
                EncryptCookies::class,
                SessionLifetime::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                EnsureSessionEpoch::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetLocale::class,
                EnsurePinChanged::class,
            ]);
    }
}
