@props(['title' => null, 'active' => 'home', 'view' => 'resident', 'viewBuilding' => null, 'residentHref' => null])
@php
    use App\Tenancy\CurrentBuilding;
    $building = CurrentBuilding::find();
    $showViewSwitch = \App\Support\ViewSwitch::canSwitch(auth()->user());
    $settings = $building?->settings;
    $showHeating = $settings !== null && ($settings->moduleEnabled('heating') || $settings->moduleEnabled('outages'));
    // Stāvvieta only when modules.parking is ON and parking gate L2 holds (MVP-SPEC C.0).
    $showParking = $building !== null && \App\Gdpr\ParkingGate::residentEnabled($building);
@endphp
{{-- Resident app shell (DESIGN-SYSTEM §4): sticky top bar, module-dependent bottom nav (3–4 items, labels always
     visible), offline banner, footer with version + privacy + "not an emergency channel". --}}
<x-layouts::base :title="$title">
    <div x-data="connectivity">
        <div x-show="offline" x-cloak class="banner banner-warning sticky top-0 z-40" role="status" style="border-radius:0">
            <x-lucide-wifi-off class="size-5 shrink-0" aria-hidden="true" />
            <span>{{ __('shell.offline') }}</span>
        </div>
    </div>

    <header class="sticky top-0 z-30 border-b border-(--color-line) bg-(--color-bg)/95 backdrop-blur-sm">
        {{-- 320px / senior mode / 200 % text (AC 16): the switcher shrinks (truncates) down to 5rem, then the bar wraps
             onto two rows instead of pushing the language toggle off-screen (found by Browser/HeatingReportSmokeTest).
             R5 (UI-013 b): one row on a 360–390 px phone for administrators too — the view switch shows only the view
             you can switch TO below 640 px, and below 400 px just its icon (the house name gets the room). --}}
        <div class="shell-bar mx-auto flex min-h-[var(--topbar-h)] w-full max-w-[40rem] flex-wrap items-center justify-between gap-2 px-4 py-1">
            @if ($building)
                <livewire:shell.building-switcher />
            @else
                <a href="{{ route('landing') }}" class="flex min-w-0 items-center gap-2 font-bold text-(--color-fg) no-underline">
                    <x-brand-mark class="size-7" />
                    <span>{{ __('common.app_name') }}</span>
                </a>
            @endif
            {{-- "Iedzīvotāja skats | Admin skats" (FIRSTRUN-001): only for someone who can administer something. Pages
                 that are themselves admin screens in this shell (/admin chooser, platform house page) pass $view. --}}
            @if ($showViewSwitch)
                <x-ui.view-switch :current="$view" :building="$building ?? $viewBuilding" :resident-href="$residentHref"
                                  phone-target-only narrow-icon-only />
            @endif
            <x-ui.language-toggle />
        </div>
    </header>

    <main id="main" class="page {{ $building ? 'page-with-nav' : '' }}">
        @if (session('status') === 'no_admin_role')
            <x-ui.banner variant="info" class="mb-4">{{ __('admin.entry.no_role') }}</x-ui.banner>
        @endif
        @if (\App\Auth\PasswordNudge::visible(auth()->user()))
            {{-- AUTH-008: once per login without a password; "Nerādīt vairs" is remembered for the account. --}}
            <x-ui.banner variant="info" icon="key-round" class="mb-4" data-testid="password-nudge">
                <p class="font-semibold">{{ __('me.password_nudge.title') }}</p>
                <p class="text-sm">{{ __('me.password_nudge.body') }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <a href="{{ route('me.security') }}#pw-h" class="btn btn-primary" data-testid="password-nudge-set">{{ __('me.password_nudge.action') }}</a>
                    <form method="POST" action="{{ route('me.password_nudge.dismiss') }}">
                        @csrf
                        <input type="hidden" name="return" value="{{ \App\Support\SafeReturn::current() }}">
                        <button type="submit" class="btn" data-testid="password-nudge-dismiss">{{ __('me.password_nudge.dismiss') }}</button>
                    </form>
                </div>
            </x-ui.banner>
        @endif
        {{ $slot }}
        <x-ui.footer :building="$building" />
    </main>

    @if ($building)
        {{-- Phones / tablets: sticky bottom bar. ≥ 1024 px: a left rail (DESIGN-SYSTEM §4), so a desktop never shows a
             bar floating across the middle of a long page (R4 design pass). --}}
        <nav class="app-nav fixed inset-x-0 bottom-0 z-30 border-t border-(--color-line) bg-(--color-surface)"
             style="padding-bottom: env(safe-area-inset-bottom)" aria-label="{{ __('nav.label') }}">
            <ul class="mx-auto flex h-[var(--bottomnav-h)] max-w-[40rem] items-stretch justify-around px-2">
                <x-ui.nav-item :href="route('building.home', $building)" icon="house" :label="__('nav.home')" :active="request()->routeIs('building.home')" />
                @if ($showHeating)
                    <x-ui.nav-item :href="$settings->moduleEnabled('heating') ? route('building.heating', $building) : route('building.water', $building)"
                                   icon="thermometer" :label="__('nav.heating')" :active="$active === 'heating' || request()->routeIs('building.heating', 'building.water', 'building.incident')" />
                @endif
                @if ($showParking)
                    <x-ui.nav-item :href="route('building.parking', $building)" icon="car" :label="__('nav.parking')" :active="$active === 'parking' || request()->routeIs('building.parking*')" />
                @endif
                <x-ui.nav-item :href="route('building.me', $building)" icon="ellipsis" :label="__('nav.more')" :active="request()->routeIs('building.me', 'building.elder')" />
            </ul>
        </nav>
    @endif
</x-layouts::base>
