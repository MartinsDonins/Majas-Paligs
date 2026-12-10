<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('comms.polls.title') }}</h1>
        <x-comms.tabs :building="$building" active="polls" />
    </section>

    <x-ui.banner variant="info" icon="info" data-testid="not-official">
        <p class="font-semibold">{{ __('comms.poll.not_official') }}</p>
        <p class="text-sm">{{ __('comms.poll.not_official_body') }}</p>
    </x-ui.banner>

    @if ($open->isEmpty() && $closed->isEmpty())
        <x-ui.empty-state :title="__('comms.polls.empty')" />
    @endif

    @if ($open->isNotEmpty())
        <section class="stack" aria-labelledby="open-h">
            <h2 id="open-h" class="text-lg">{{ __('comms.polls.open') }}</h2>
            @foreach ($open as $p)
                <a href="{{ route('building.polls.show', [$building, $p->id]) }}" class="card stack no-underline text-(--color-fg)" wire:navigate data-testid="poll-{{ $p->id }}">
                    <span class="block text-lg font-bold">{{ $p->getTranslation('question', app()->getLocale()) }}</span>
                    <span class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="chip tnum"><x-lucide-clock class="size-4" aria-hidden="true" /> {{ __('comms.polls.until', ['date' => $p->closes_at->setTimezone('Europe/Riga')->format('d.m.Y H:i')]) }}</span>
                        @if (isset($voted[$p->id]))
                            <span class="chip chip-success"><x-lucide-circle-check class="size-4" aria-hidden="true" /> {{ __('comms.polls.answered') }}</span>
                        @endif
                    </span>
                </a>
            @endforeach
        </section>
    @endif

    @if ($closed->isNotEmpty())
        <section class="stack" aria-labelledby="closed-h">
            <h2 id="closed-h" class="text-lg">{{ __('comms.polls.closed') }}</h2>
            @foreach ($closed as $p)
                <a href="{{ route('building.polls.show', [$building, $p->id]) }}" class="card stack no-underline text-(--color-fg)" wire:navigate>
                    <span class="block font-bold">{{ $p->getTranslation('question', app()->getLocale()) }}</span>
                    <span class="block text-sm muted">{{ trans_choice('comms.polls.answers', (int) $p->votes_count, ['count' => (int) $p->votes_count]) }}</span>
                </a>
            @endforeach
        </section>
    @endif
</div>
