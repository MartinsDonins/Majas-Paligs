<div class="stack-lg">
    <section class="stack">
        <a href="{{ route('building.parking', $building) }}" class="text-sm" wire:navigate>
            <x-lucide-arrow-left class="inline size-4" aria-hidden="true" /> {{ __('parking.lookup.title') }}
        </a>
        <h1 class="page-title">{{ __('neighbours.pass.title') }}</h1>
        <p class="muted">{{ __('neighbours.pass.intro') }}</p>
    </section>

    @if (! $canIssue)
        <x-ui.banner variant="info" icon="clock">{{ __('neighbours.pass.cannot_issue') }}</x-ui.banner>
    @else
        <p class="text-sm muted tnum" data-testid="pass-usage">{{ __('neighbours.pass.usage', ['used' => $used, 'month' => $monthLimit, 'active' => $active, 'max' => $activeLimit]) }}</p>

        @if ($state === 'issued')
            <section class="lookup-result" data-result="issued" role="status" aria-live="polite" data-testid="pass-result">
                <x-lucide-ticket class="lookup-icon size-16" aria-hidden="true" />
                <p class="lookup-word">{{ __('neighbours.pass.issued') }}</p>
                <p class="muted tnum">{{ __('neighbours.pass.issued_until', ['until' => $issuedUntil]) }}</p>
            </section>
            <button type="button" wire:click="again" class="btn btn-primary btn-block btn-lg">{{ __('neighbours.pass.again') }}</button>
        @else
            @if ($state === 'ended')
                <x-ui.banner variant="info" icon="circle-check">{{ __('neighbours.pass.ended') }}</x-ui.banner>
            @elseif (in_array($state, ['limit_active', 'limit_month', 'invalid_hours'], true))
                <x-ui.banner variant="warning" icon="hand">{{ __('neighbours.pass.error.'.$state, ['month' => $monthLimit, 'max' => $activeLimit]) }}</x-ui.banner>
            @endif

            <section class="card stack" aria-labelledby="pass-h">
                <h2 id="pass-h" class="text-lg">{{ __('neighbours.pass.new') }}</h2>
                <form x-data="plateForm" data-method="issue" x-on:submit="submit" class="stack" novalidate>
                    <x-ui.plate-input id="pass-plate" :error="$state === 'invalid' ? __('parking.plate.invalid') : null" />

                    <fieldset class="stack">
                        <legend class="field-label">{{ __('neighbours.pass.duration') }}</legend>
                        <div class="reason-chips" data-testid="pass-hours">
                            @foreach ($hoursOptions as $h)
                                <button type="button" wire:click="setHours({{ $h }})" aria-pressed="{{ $hours === $h ? 'true' : 'false' }}" data-hours="{{ $h }}">
                                    {{ trans_choice('neighbours.pass.hours', $h, ['n' => $h]) }}
                                </button>
                            @endforeach
                        </div>
                    </fieldset>

                    <div x-data="connectivity">
                        <div x-show="offline" x-cloak class="banner banner-warning mb-3" role="status">
                            <x-lucide-wifi-off class="size-5 shrink-0" aria-hidden="true" /> <span>{{ __('shell.offline') }}</span>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block btn-lg" data-requires-online wire:loading.attr="disabled">
                            <x-lucide-ticket class="size-5" aria-hidden="true" /> {{ __('neighbours.pass.submit') }}
                        </button>
                    </div>
                </form>
                <p class="flex items-start gap-2 text-sm muted">
                    <x-lucide-lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.pass.privacy') }}
                </p>
            </section>
        @endif

        @if ($mine !== [])
            <section class="card stack" aria-labelledby="my-passes-h" data-testid="my-passes">
                <h2 id="my-passes-h" class="text-lg">{{ __('neighbours.pass.mine') }}</h2>
                <ul>
                    @foreach ($mine as $p)
                        <li class="list-row" wire:key="pass-{{ $p['id'] }}">
                            <span>
                                <span class="block font-semibold tnum plate-text">{{ $p['plate'] }}</span>
                                <span class="text-sm muted tnum">{{ $p['from'] }} – {{ $p['until'] }}</span>
                            </span>
                            @if ($p['active'])
                                <button type="button" class="btn" wire:click="endPass('{{ $p['id'] }}')"
                                        wire:confirm="{{ __('neighbours.pass.end_confirm') }}">{{ __('neighbours.pass.end') }}</button>
                            @else
                                <span class="chip text-xs">{{ __('neighbours.pass.over') }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
</div>
