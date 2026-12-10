<div class="stack-lg">
    <section class="stack">
        <a href="{{ route('building.parking', $building) }}" class="text-sm" wire:navigate>
            <x-lucide-arrow-left class="inline size-4" aria-hidden="true" /> {{ __('parking.lookup.title') }}
        </a>
        <h1 class="page-title">{{ __('neighbours.notify.title') }}</h1>
        <p class="muted">{{ __('neighbours.notify.intro') }}</p>
    </section>

    @if (! $canSend)
        <x-ui.banner variant="info" icon="clock">{{ __('parking.pending_read_only') }}</x-ui.banner>
    @elseif (in_array($state, ['sent', 'not_registered'], true))
        {{-- The ONLY answer: sent / the car is not registered here. Never an apartment, a name or how many were told. --}}
        <section class="lookup-result" data-result="{{ $state }}" role="status" aria-live="polite" data-testid="notify-result">
            @if ($state === 'sent')
                <x-lucide-send class="lookup-icon size-16" aria-hidden="true" />
                <p class="lookup-word">{{ __('neighbours.notify.sent') }}</p>
                <p class="muted">{{ __('neighbours.notify.sent_hint') }}</p>
            @else
                <x-lucide-info class="lookup-icon size-16" aria-hidden="true" />
                <p class="lookup-word">{{ __('neighbours.notify.not_registered') }}</p>
                <p class="muted">{{ __('neighbours.notify.not_registered_hint') }}</p>
            @endif
            <p class="flex items-center justify-center gap-2 text-sm muted">
                <x-lucide-lock class="size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.notify.logged') }}
            </p>
        </section>
        <button type="button" wire:click="again" class="btn btn-primary btn-block btn-lg">{{ __('neighbours.notify.again') }}</button>
    @elseif ($state === 'limit')
        <x-ui.banner variant="warning" icon="hand">{{ __('neighbours.notify.limit') }}</x-ui.banner>
    @else
        <section class="card stack" aria-labelledby="notify-h">
            <h2 id="notify-h" class="sr-only">{{ __('neighbours.notify.title') }}</h2>

            @if ($retryAfter)
                <x-parking.retry :seconds="$retryAfter" />
            @endif

            <form x-data="plateForm" data-method="send" data-keep="1" x-on:submit="submit" class="stack" novalidate>
                <x-ui.plate-input id="notify-plate" :error="$state === 'invalid' ? __('parking.plate.invalid') : null" />

                <fieldset class="stack">
                    <legend class="field-label">{{ __('neighbours.notify.reason') }}</legend>
                    <div class="reason-chips" data-testid="notify-reasons">
                        @foreach ($reasons as $r)
                            <button type="button" wire:click="setReason('{{ $r->value }}')" aria-pressed="{{ $reason === $r->value ? 'true' : 'false' }}"
                                    data-reason="{{ $r->value }}">
                                {{ $r->label() }}
                            </button>
                        @endforeach
                    </div>
                    @if ($state === 'no_reason')
                        <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.notify.pick_reason') }}</p>
                    @endif
                </fieldset>

                <details class="disclosure" @if ($note !== '' || $textError) open @endif>
                    <summary>{{ __('neighbours.notify.note') }}</summary>
                    <div class="pt-3">
                        <x-ui.field id="notify-note" :label="__('neighbours.notify.note_label')" :help="__('neighbours.notify.note_help')"
                                    :error="$textError ? __('neighbours.text_error.'.$textError) : null">
                            <textarea id="notify-note" wire:model="note" class="input" rows="2" maxlength="200" data-testid="notify-note"
                                      aria-describedby="notify-note-help{{ $textError ? ' notify-note-error' : '' }}"
                                      @if ($textError) aria-invalid="true" @endif></textarea>
                        </x-ui.field>
                    </div>
                </details>

                <div x-data="connectivity">
                    <div x-show="offline" x-cloak class="banner banner-warning mb-3" role="status">
                        <x-lucide-wifi-off class="size-5 shrink-0" aria-hidden="true" /> <span>{{ __('shell.offline') }}</span>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block btn-lg" data-requires-online wire:loading.attr="disabled">
                        <x-lucide-send class="size-5" aria-hidden="true" /> {{ __('neighbours.notify.submit') }}
                    </button>
                </div>
            </form>

            <p class="flex items-start gap-2 text-sm muted">
                <x-lucide-lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.notify.privacy') }}
            </p>
        </section>
    @endif
</div>
