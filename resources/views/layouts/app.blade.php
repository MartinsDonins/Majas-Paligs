@props(['title' => null, 'active' => 'home', 'view' => 'resident', 'viewBuilding' => null, 'residentHref' => null])
@php
    use App\Tenancy\CurrentBuilding;
    $building = CurrentBuilding::find();
    $showViewSwitch = \App\Support\ViewSwitch::canSwitch(auth()->user());
    // Bottom bar: Sākums · up to two module slots (Stāvvieta → Ziņas → Siltums → Māja) · Vairāk; the rest is listed on Vairāk
    // (App\Support\ResidentNav — five labels clip at 320–360 px in RU / with 200 % text).
    $nav = $building !== null ? \App\Support\ResidentNav::for($building, $active) : null;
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
        {{-- 320px / senior mode / 200 % text (AC 16): the switcher shrinks (truncates) down to 7rem, then the bar wraps
             onto two rows instead of pushing the language toggle off-screen (found by Browser/HeatingReportSmokeTest). --}}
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
                {{-- Phones: its own full-width row under the house pill + LV/RU (three rows at 375 px otherwise). --}}
                <x-ui.view-switch :current="$view" :building="$building ?? $viewBuilding" :resident-href="$residentHref"
                                  class="order-last w-full sm:order-none sm:w-auto" />
            @endif
            <x-ui.language-toggle />
        </div>
    </header>

    <main id="main" class="page {{ $building ? 'page-with-nav' : '' }}">
        @if (session('status') === 'no_admin_role')
            <x-ui.banner variant="info" class="mb-4">{{ __('admin.entry.no_role') }}</x-ui.banner>
        @endif
        {{ $slot }}
        <x-ui.footer :building="$building" />
    </main>

    @if ($building)
        {{-- Phones / tablets: sticky bottom bar. ≥ 1024 px: a left rail (DESIGN-SYSTEM §4), so a desktop never shows a
             bar floating across the middle of a long page (R4 design pass). --}}
        <nav class="app-nav fixed inset-x-0 bottom-0 z-30 border-t border-(--color-line) bg-(--color-surface)"
             style="padding-bottom: env(safe-area-inset-bottom)" aria-label="{{ __('nav.label') }}">
            <ul class="mx-auto flex h-[var(--bottomnav-h)] max-w-[40rem] items-stretch justify-around px-1">
                <x-ui.nav-item :href="route('building.home', $building)" icon="house" :label="__('nav.home')" :active="request()->routeIs('building.home')" />
                @foreach ($nav['bar'] as $item)
                    <x-ui.nav-item :href="$item['href']" :icon="$item['icon']" :label="$item['label']" :active="$item['active']" />
                @endforeach
                <x-ui.nav-item :href="route('building.me', $building)" icon="ellipsis" :label="__('nav.more')" :active="$nav['more_active']" />
            </ul>
        </nav>
    @endif
</x-layouts::base>
