@props(['building'])
{{-- Home card for the round-5 modules (counts only): open requests to the manager, open entries of my stairwell's log,
     the latest water-loss month. Nothing is rendered while all three modules are off. --}}
@php
    $settings = $building->settings;
    $requestsOn = $settings->moduleEnabled('requests');
    $logOn = $settings->moduleEnabled('stairwell_log');
    $waterOn = $settings->moduleEnabled('water');
    $openRequests = $requestsOn ? \App\Models\HouseRequest::query()->open()->count() : 0;
    $sectionId = $logOn && auth()->user() ? app(\App\Policies\StairwellLogPolicy::class)->residentSectionId(auth()->user()) : null;
    $openLog = $sectionId !== null ? \App\Models\StairwellLogEntry::query()->open()->where('section_id', $sectionId)->count() : 0;
@endphp
@if ($requestsOn || $logOn || $waterOn)
    <section class="card stack" aria-labelledby="house-card-h" data-testid="home-house-card">
        <h2 id="house-card-h" class="text-lg">{{ __('house.hub.title') }}</h2>
        <ul>
            @if ($requestsOn)
                <li><a href="{{ route('building.requests', $building) }}" wire:navigate class="list-row no-underline text-(--color-fg)">
                    <span class="flex items-center gap-3"><x-lucide-clipboard-list class="size-6 text-(--color-accent)" aria-hidden="true" /><span class="font-semibold">{{ __('house.request.title') }}</span></span>
                    <span class="chip tnum shrink-0">{{ $openRequests }}</span>
                </a></li>
            @endif
            @if ($logOn)
                <li><a href="{{ route('building.log', $building) }}" wire:navigate class="list-row no-underline text-(--color-fg)">
                    <span class="flex items-center gap-3"><x-lucide-notebook-pen class="size-6 text-(--color-accent)" aria-hidden="true" /><span class="font-semibold">{{ __('house.log.title') }}</span></span>
                    <span class="chip tnum shrink-0">{{ $openLog }}</span>
                </a></li>
            @endif
            @if ($waterOn)
                <li><a href="{{ route('building.water-loss', $building) }}" wire:navigate class="list-row no-underline text-(--color-fg)">
                    <span class="flex items-center gap-3"><x-lucide-droplets class="size-6 text-(--color-accent)" aria-hidden="true" /><span class="font-semibold">{{ __('house.water.title') }}</span></span>
                    <x-lucide-chevron-right class="size-5" aria-hidden="true" />
                </a></li>
            @endif
        </ul>
    </section>
@endif
