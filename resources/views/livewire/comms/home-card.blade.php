<div>
    @if ($enabled)
        {{-- "Mājas ziņas" on Home (round 5): newest / pinned notices, the next calendar entries, open polls. --}}
        <section class="card stack" aria-labelledby="comms-home-h" data-testid="comms-home">
            <h2 id="comms-home-h" class="text-lg">{{ __('comms.home.title') }}</h2>

            @if ($showAnnouncements)
                @forelse ($announcements as $a)
                    <a href="{{ route('building.info.show', [$building, $a->id]) }}" class="list-row no-underline text-(--color-fg)" wire:navigate>
                        <span class="flex min-w-0 items-center gap-3">
                            <x-dynamic-component :component="'lucide-'.($a->pinned ? 'pin' : $a->category->icon())" class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                            <span class="min-w-0 font-semibold [overflow-wrap:anywhere]">{{ $a->getTranslation('title', app()->getLocale()) }}</span>
                        </span>
                        <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
                    </a>
                @empty
                    <p class="text-sm muted">{{ __('comms.home.no_news') }}</p>
                @endforelse
            @endif

            @if ($showCalendar)
                <h3 class="text-base font-bold">{{ __('comms.home.upcoming') }}</h3>
                @forelse ($events as $e)
                    <a href="{{ route('building.calendar', $building) }}#e-{{ $e->id }}" class="list-row no-underline text-(--color-fg)" data-testid="home-event">
                        <span class="flex min-w-0 items-center gap-3">
                            <x-dynamic-component :component="'lucide-'.$e->kind->icon()" class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                            <span class="min-w-0">
                                <span class="block font-semibold [overflow-wrap:anywhere]">{{ $e->getTranslation('title', app()->getLocale()) }}</span>
                                <span class="block text-sm muted tnum">{{ $e->starts_at->setTimezone('Europe/Riga')->format('d.m. H:i') }} · {{ $e->kind->label() }}</span>
                            </span>
                        </span>
                        <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
                    </a>
                @empty
                    <p class="text-sm muted">{{ __('comms.home.no_events') }}</p>
                @endforelse
            @endif

            @if ($showPolls && $openPolls > 0)
                <a href="{{ route('building.polls', $building) }}" class="list-row no-underline text-(--color-fg)" wire:navigate>
                    <span class="flex items-center gap-3">
                        <x-lucide-chart-bar class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                        <span class="font-semibold">{{ trans_choice('comms.home.polls', $openPolls, ['count' => $openPolls]) }}</span>
                    </span>
                    <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
                </a>
            @endif

            <a href="{{ $showAnnouncements ? route('building.info', $building) : ($showCalendar ? route('building.calendar', $building) : route('building.polls', $building)) }}" class="btn btn-block" wire:navigate>
                {{ __('comms.home.all') }}
            </a>
        </section>
    @endif
</div>
