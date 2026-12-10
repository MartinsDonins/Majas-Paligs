@props(['building', 'notices' => [], 'withLookup' => false, 'context' => 'parking'])
{{-- Round 5 neighbour parking tools (PARK-024, App\Support\ParkingTools): "Viesa caurlaide", "Paziņot īpašniekam",
     "Ziņot par pārkāpumu" as one card of list rows (icon + label + one-line hint, so the digital guest pass is never
     mistaken for the "Viesa caurlaide" tab of the lookup form, nor the problem report for the "Ziņot" tab). Hosted by
     the "Stāvvieta" page; Home adds the recent notices about the person's own cars, Vairāk adds "Atrodi caurlaidi".
     Renders nothing while resident parking or all three house toggles are off. --}}
@php
    $tools = \App\Support\ParkingTools::for($building);
@endphp
@if ($tools !== [])
    <section class="card stack" aria-labelledby="{{ $context }}-tools-h" data-testid="neighbour-links" data-context="{{ $context }}">
        <h2 id="{{ $context }}-tools-h" class="text-lg">{{ __('neighbours.links_label') }}</h2>

        @if ($notices !== [])
            {{-- Reason + time only; never who sent it (OwnerNoticeService::recentFor). --}}
            <a href="{{ route('building.parking.mine', $building) }}" wire:navigate class="banner banner-warning no-underline text-(--color-fg)" data-testid="tools-notices">
                <x-lucide-bell-ring class="size-5 shrink-0" aria-hidden="true" />
                <span>
                    <span class="block font-semibold">{{ __('neighbours.notice.recent') }}</span>
                    <span class="block text-sm tnum">{{ $notices[0]['category']->label() }} · {{ $notices[0]['at']->timezone('Europe/Riga')->format('d.m. H:i') }}</span>
                </span>
            </a>
        @endif

        <ul>
            @if ($withLookup)
                <li><a href="{{ route('building.parking', $building) }}" wire:navigate class="list-row no-underline text-(--color-fg)" data-testid="tool-lookup">
                    <span class="flex min-w-0 items-center gap-3">
                        <x-lucide-search class="size-6 shrink-0 text-(--color-accent)" aria-hidden="true" />
                        <span class="font-semibold">{{ __('parking.lookup.title') }}</span>
                    </span>
                    <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
                </a></li>
            @endif
            @foreach ($tools as $tool)
                <li><a href="{{ $tool['href'] }}" wire:navigate class="list-row no-underline text-(--color-fg)" data-testid="tool-{{ $tool['key'] }}">
                    <span class="flex min-w-0 items-center gap-3">
                        <x-dynamic-component :component="'lucide-'.$tool['icon']" class="size-6 shrink-0 text-(--color-accent)" aria-hidden="true" />
                        <span class="grid min-w-0">
                            <span class="font-semibold">{{ $tool['label'] }}</span>
                            <span class="text-sm muted">{{ $tool['hint'] }}</span>
                        </span>
                    </span>
                    <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
                </a></li>
            @endforeach
        </ul>
    </section>
@endif
