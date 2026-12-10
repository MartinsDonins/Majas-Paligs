<div class="stack-lg">
    <a href="{{ route('building.polls', $building) }}" class="btn-link inline-flex items-center gap-1" wire:navigate>
        <x-lucide-chevron-left class="size-4" aria-hidden="true" /> {{ __('common.back') }}
    </a>

    <x-ui.banner variant="info" icon="info" data-testid="not-official">
        <p class="font-semibold">{{ __('comms.poll.not_official') }}</p>
        <p class="text-sm">{{ __('comms.poll.not_official_body') }}</p>
    </x-ui.banner>

    <section class="card stack" aria-labelledby="poll-h" data-testid="poll-detail">
        <x-comms.scope-chip :section="$poll->section" class="self-start" />
        <h1 id="poll-h" class="text-2xl">{{ $question }}</h1>
        @if ($body)
            <x-comms.plain-text :text="$body" class="text-sm" />
        @endif
        <p class="text-sm muted tnum">
            {{ $poll->isClosed() ? __('comms.poll.closed_at', ['date' => $poll->endedAt()->setTimezone('Europe/Riga')->format('d.m.Y H:i')]) : __('comms.polls.until', ['date' => $poll->closes_at->setTimezone('Europe/Riga')->format('d.m.Y H:i')]) }}
        </p>

        @if ($canVote)
            <fieldset class="stack" data-testid="poll-options">
                <legend class="font-semibold">{{ $myVote ? __('comms.poll.change') : __('comms.poll.choose') }}</legend>
                @foreach ($poll->options as $option)
                    <button type="button" wire:click="vote({{ $option->id }})" wire:loading.attr="disabled"
                            class="btn btn-block justify-start text-left {{ $myVote === $option->id ? 'btn-primary' : '' }}"
                            @if ($myVote === $option->id) aria-pressed="true" @else aria-pressed="false" @endif
                            data-testid="option-{{ $option->position }}">
                        @if ($myVote === $option->id)
                            <x-lucide-circle-check class="size-5 shrink-0" aria-hidden="true" />
                        @else
                            <x-lucide-circle class="size-5 shrink-0" aria-hidden="true" />
                        @endif
                        <span class="[overflow-wrap:anywhere]">{{ $option->getTranslation('label', app()->getLocale()) }}</span>
                    </button>
                @endforeach
                <p class="text-sm muted">{{ __('comms.poll.one_per_apartment') }}</p>
            </fieldset>
        @elseif (! $poll->isClosed())
            <p class="text-sm" data-testid="cannot-vote">{{ __('comms.poll.cannot_vote') }}</p>
        @endif

        @error('option') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        @if ($message)
            <p role="status" class="font-semibold text-(--color-success)" data-testid="poll-thanks">{{ $message }}</p>
        @endif
    </section>

    @if ($showResults)
        <section class="card stack" aria-labelledby="results-h" data-testid="poll-results">
            <h2 id="results-h" class="text-lg">{{ __('comms.poll.results') }}</h2>
            <ul class="stack">
                @foreach ($results['options'] as $r)
                    @php($pct = $results['total'] > 0 ? (int) round($r['count'] * 100 / $results['total']) : 0)
                    <li class="stack gap-1">
                        <span class="flex items-baseline justify-between gap-2">
                            <span class="[overflow-wrap:anywhere]">{{ $r['label'] }}</span>
                            <span class="shrink-0 font-semibold tnum">{{ $r['count'] }} · {{ $pct }}%</span>
                        </span>
                        <span class="block h-3 rounded-full bg-(--color-surface-2)" aria-hidden="true">
                            <span class="block h-3 rounded-full bg-(--color-accent)" style="width: {{ $pct }}%"></span>
                        </span>
                    </li>
                @endforeach
            </ul>
            <p class="text-sm muted">
                {{ trans_choice('comms.polls.answers', $results['total'], ['count' => $results['total']]) }}@if ($apartmentsInScope) · {{ __('comms.poll.of_apartments', ['count' => $apartmentsInScope]) }}@endif
            </p>
            <p class="text-sm muted">{{ __('comms.poll.counts_only') }}</p>
        </section>
    @else
        <p class="text-sm muted">{{ __('comms.poll.results_after') }}</p>
    @endif
</div>
