@props(['building', 'active' => 'hub'])
{{-- Round 5 sub-navigation: Pieteikumi · Žurnāls · Ūdens — only the modules this house switched on (labels always visible). --}}
@php
    $settings = $building->settings;
    $tabs = array_filter([
        'requests' => $settings->moduleEnabled('requests') ? ['route' => 'building.requests', 'icon' => 'clipboard-list'] : null,
        'log' => $settings->moduleEnabled('stairwell_log') ? ['route' => 'building.log', 'icon' => 'notebook-pen'] : null,
        'water' => $settings->moduleEnabled('water') ? ['route' => 'building.water-loss', 'icon' => 'droplets'] : null,
    ]);
@endphp
@if (count($tabs) > 1)
    <nav class="segmented {{ count($tabs) > 2 ? 'segmented-wrap' : '' }}" aria-label="{{ __('house.tabs.label') }}">
        @foreach ($tabs as $key => $tab)
            <a href="{{ route($tab['route'], $building) }}" wire:navigate @if ($active === $key) aria-current="page" @endif>
                <x-dynamic-component :component="'lucide-'.$tab['icon']" class="size-5" aria-hidden="true" /> {{ __('house.tabs.'.$key) }}
            </a>
        @endforeach
    </nav>
@endif
