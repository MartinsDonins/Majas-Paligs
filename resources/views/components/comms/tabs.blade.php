@props(['building', 'active' => 'info'])
@php($s = $building->settings)
{{-- "Ziņas" sub-navigation (round 5): only the switched-on modules; labels always visible, wraps in RU. --}}
<nav class="segmented segmented-wrap" aria-label="{{ __('comms.tabs.label') }}" data-testid="comms-tabs">
    @foreach (array_filter([
        'info' => $s->moduleEnabled('announcements') ? ['route' => 'building.info', 'icon' => 'megaphone'] : null,
        'calendar' => $s->moduleEnabled('calendar') ? ['route' => 'building.calendar', 'icon' => 'calendar-days'] : null,
        'polls' => $s->moduleEnabled('polls') ? ['route' => 'building.polls', 'icon' => 'chart-bar'] : null,
        'notifications' => ['route' => 'building.notifications', 'icon' => 'bell'],
    ]) as $key => $tab)
        <a href="{{ route($tab['route'], $building) }}" wire:navigate @if ($active === $key) aria-current="page" @endif>
            <x-dynamic-component :component="'lucide-'.$tab['icon']" class="size-5" aria-hidden="true" /> {{ __('comms.tabs.'.$key) }}
        </a>
    @endforeach
</nav>
