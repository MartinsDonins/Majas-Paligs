<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('house.hub.title') }}</h1>
        <p class="muted">{{ __('house.hub.lead') }}</p>
    </section>

    @if ($requestsOn)
        <section class="card stack" aria-labelledby="hub-requests-h" data-testid="hub-requests">
            <h2 id="hub-requests-h" class="flex items-center gap-2 text-lg"><x-lucide-clipboard-list class="size-6 text-(--color-accent)" aria-hidden="true" /> {{ __('house.request.title') }}</h2>
            <p class="tnum">{{ \App\Support\Copy::count('house.hub.open_requests', $openRequests) }}
                @if ($reportedRequests > 0) · {{ \App\Support\Copy::count('house.hub.reported_requests', $reportedRequests) }}@endif</p>
            <div class="grid gap-2 sm:grid-cols-2">
                <a href="{{ route('building.requests', $building) }}" wire:navigate class="btn btn-block">{{ __('house.hub.see_requests') }}</a>
                <a href="{{ route('building.requests', $building) }}?new=1" class="btn btn-primary btn-block"><x-lucide-plus class="size-5" aria-hidden="true" /> {{ __('house.request.new') }}</a>
            </div>
        </section>
    @endif

    @if ($logOn)
        <section class="card stack" aria-labelledby="hub-log-h" data-testid="hub-log">
            <h2 id="hub-log-h" class="flex items-center gap-2 text-lg"><x-lucide-notebook-pen class="size-6 text-(--color-accent)" aria-hidden="true" /> {{ __('house.log.title') }}</h2>
            <p class="tnum">{{ \App\Support\Copy::count('house.hub.open_log', $openLog) }}</p>
            <a href="{{ route('building.log', $building) }}" wire:navigate class="btn btn-block">{{ __('house.hub.see_log') }}</a>
        </section>
    @endif

    @if ($waterOn)
        <section class="card stack" aria-labelledby="hub-water-h" data-testid="hub-water">
            <h2 id="hub-water-h" class="flex items-center gap-2 text-lg"><x-lucide-droplets class="size-6 text-(--color-accent)" aria-hidden="true" /> {{ __('house.water.title') }}</h2>
            @if ($water && $water['latest'])
                <p class="tnum">{{ __('house.hub.water_latest', ['month' => $water['latest']->period->format('m.Y'), 'eur' => number_format($water['latest']->perApartmentEur(), 2, ',', ' ')]) }}</p>
            @else
                <p class="muted">{{ __('house.water.empty') }}</p>
            @endif
            <a href="{{ route('building.water-loss', $building) }}" wire:navigate class="btn btn-block">{{ __('house.hub.see_water') }}</a>
        </section>
    @endif
</div>
