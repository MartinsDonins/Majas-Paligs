<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('parking.lookup.title') }}</h1>
        <x-parking.tabs :building="$building" active="lookup" />
        <livewire:parking.legal-banner />
    </section>

    @if (! $canLookup)
        <x-ui.banner variant="info" icon="clock">{{ __('parking.pending_read_only') }}</x-ui.banner>
    @else
        {{-- "Auto numurs" | "Viesa caurlaide" (server state; labels always visible, 48 px). --}}
        <div class="segmented" role="tablist" aria-label="{{ __('parking.find.tabs_label') }}" data-testid="find-tabs">
            <button type="button" role="tab" id="find-tab-find" wire:click="setTab('find')" aria-selected="{{ $tab === 'find' ? 'true' : 'false' }}"
                    aria-controls="find-panel">
                <x-lucide-search class="size-5" aria-hidden="true" /> {{ __('parking.find.tab_plate') }}
            </button>
            <button type="button" role="tab" id="find-tab-guest" wire:click="setTab('guest')" aria-selected="{{ $tab === 'guest' ? 'true' : 'false' }}"
                    aria-controls="find-panel" data-testid="find-tab-guest">
                <x-lucide-ticket class="size-5" aria-hidden="true" /> {{ __('parking.find.tab_guest') }}
            </button>
        </div>

        <div id="find-panel" role="tabpanel" aria-labelledby="find-tab-{{ $tab }}" class="stack-lg">
            @if ($retryAfter)
                <x-parking.retry :seconds="$retryAfter" wire:key="retry-{{ $retryAfter }}" />
            @endif

            @if ($tab === 'find' && $registered !== null)
                {{-- The ONLY registry datum a resident gets: yes / no. Never an apartment, permit type or history. --}}
                <section class="lookup-result" data-result="{{ $registered ? 'yes' : 'no' }}" role="status" aria-live="polite">
                    @if ($registered)
                        <x-lucide-circle-check class="lookup-icon size-16" aria-hidden="true" />
                        <p class="lookup-word">{{ __('parking.lookup.registered') }}</p>
                        <p class="muted">{{ __('parking.find.registered_hint') }}</p>
                    @elseif ($guestUntil)
                        {{-- Round 5 guest pass: the time it is valid until, never the apartment that issued it. --}}
                        <x-lucide-ticket class="lookup-icon size-16" aria-hidden="true" />
                        <p class="lookup-word" data-testid="guest-pass-until">{{ __('neighbours.lookup.guest_pass', ['time' => $guestUntil]) }}</p>
                        <p class="muted">{{ __('neighbours.lookup.guest_pass_hint') }}</p>
                    @else
                        <x-lucide-info class="lookup-icon size-16" aria-hidden="true" />
                        <p class="lookup-word">{{ __('parking.lookup.not_found') }}</p>
                        <p class="muted">{{ __('parking.lookup.not_found_hint') }}</p>
                    @endif
                    <p class="text-sm muted tnum">{{ __('parking.lookup.completeness', ['percent' => $completeness['percent']]) }}</p>
                    <p class="flex items-center justify-center gap-2 text-sm muted">
                        <x-lucide-lock class="size-4 shrink-0" aria-hidden="true" /> {{ __('parking.lookup.logged') }}
                    </p>
                </section>
                <div class="grid gap-3 sm:grid-cols-2">
                    <button type="button" wire:click="again" class="btn btn-primary btn-block btn-lg">
                        <x-lucide-search class="size-5" aria-hidden="true" /> {{ __('parking.lookup.again') }}
                    </button>
                    @unless ($registered || $guestUntil)
                        <a href="{{ route('building.parking.sighting', $building) }}" class="btn btn-block btn-lg" wire:navigate>
                            <x-lucide-flag class="size-5" aria-hidden="true" /> {{ __('parking.lookup.report') }}
                        </a>
                    @endunless
                </div>
            @elseif ($tab === 'guest' && $guestFound !== null)
                <section class="lookup-result" data-result="noted" role="status" aria-live="polite" data-testid="guest-result">
                    <x-lucide-circle-check class="lookup-icon size-16" aria-hidden="true" />
                    <p class="lookup-word">{{ __('parking.guest.thanks') }}</p>
                    <p class="muted" data-testid="guest-found" data-found="{{ $guestFound ? 'yes' : 'no' }}">
                        {{ $guestFound ? __('parking.guest.permit_found') : __('parking.guest.permit_not_found') }}
                    </p>
                    <p class="flex items-center justify-center gap-2 text-sm muted">
                        <x-lucide-lock class="size-4 shrink-0" aria-hidden="true" /> {{ __('parking.guest.logged') }}
                    </p>
                </section>
                <button type="button" wire:click="again" class="btn btn-primary btn-block btn-lg">
                    <x-lucide-ticket class="size-5" aria-hidden="true" /> {{ __('parking.guest.again') }}
                </button>
            @elseif ($tab === 'guest')
                <section class="card stack" aria-labelledby="guest-form-h">
                    <h2 id="guest-form-h" class="text-lg">{{ __('parking.guest.question') }}</h2>
                    <p class="text-sm muted">{{ __('parking.guest.intro') }}</p>

                    @if (! $canReport)
                        <x-ui.banner variant="info" icon="clock">{{ __('parking.pending_read_only') }}</x-ui.banner>
                    @else
                        <form x-data="plateForm" data-method="reportGuest" data-keep="1" x-on:submit="submit" class="stack" novalidate>
                            <x-ui.field id="guest-number" :label="__('parking.guest.number')" :help="__('parking.guest.number_help')"
                                        :error="$error === 'invalid_number' ? __('parking.guest.number_invalid') : null">
                                <input id="guest-number" type="text" wire:model="guestNumber" class="input input-lg tnum" maxlength="32"
                                       autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="text" required
                                       data-testid="guest-number"
                                       aria-describedby="guest-number-help{{ $error === 'invalid_number' ? ' guest-number-error' : '' }}"
                                       @if ($error === 'invalid_number') aria-invalid="true" @endif>
                            </x-ui.field>

                            <x-ui.plate-input id="guest-plate" :error="$error === 'invalid' ? __('parking.plate.invalid') : null" />

                            <div x-data="connectivity">
                                <div x-show="offline" x-cloak class="banner banner-warning mb-3" role="status">
                                    <x-lucide-wifi-off class="size-5 shrink-0" aria-hidden="true" /> <span>{{ __('shell.offline') }}</span>
                                </div>
                                <button type="submit" class="btn btn-primary btn-block btn-lg" data-requires-online wire:loading.attr="disabled">
                                    <x-lucide-check class="size-5" aria-hidden="true" /> {{ __('parking.guest.submit') }}
                                </button>
                            </div>
                        </form>
                    @endif

                    <p class="flex items-start gap-2 text-sm muted">
                        <x-lucide-lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('parking.guest.privacy') }}
                    </p>
                </section>
            @else
                <section class="card stack" aria-labelledby="lookup-form-h">
                    <h2 id="lookup-form-h" class="text-lg">{{ __('parking.lookup.question') }}</h2>

                    <form x-data="plateForm" data-method="check" x-on:submit="submit" class="stack" novalidate>
                        <x-ui.plate-input id="lookup-plate" :error="$error === 'invalid' ? __('parking.plate.invalid') : null" />

                        <div x-data="connectivity">
                            <div x-show="offline" x-cloak class="banner banner-warning mb-3" role="status">
                                <x-lucide-wifi-off class="size-5 shrink-0" aria-hidden="true" /> <span>{{ __('shell.offline') }}</span>
                            </div>
                            <button type="submit" class="btn btn-primary btn-block btn-lg" data-requires-online wire:loading.attr="disabled">
                                <x-lucide-search class="size-5" aria-hidden="true" /> {{ __('parking.lookup.submit') }}
                            </button>
                        </div>

                        {{-- Optional (owner 2026-12-09: the reason must not block the simple flow); default "Nepazīstams auto". --}}
                        <details class="disclosure" @if ($reason !== 'unknown_car') open @endif>
                            <summary>{{ __('parking.lookup.reason') }}</summary>
                            <div class="reason-chips pt-3">
                                @foreach ($reasons as $r)
                                    <button type="button" wire:click="setReason('{{ $r }}')" aria-pressed="{{ $reason === $r ? 'true' : 'false' }}">
                                        {{ __('enum.lookup_reason.'.$r) }}
                                    </button>
                                @endforeach
                            </div>
                        </details>
                    </form>

                    <p class="flex items-start gap-2 text-sm muted">
                        <x-lucide-lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('parking.lookup.logged_hint') }}
                    </p>
                </section>

                @if ($features !== [])
                    {{-- Round 5 house toggles: own pages linked from here (the four-tab bar stays as it is). --}}
                    <nav class="grid gap-2 sm:grid-cols-3" aria-label="{{ __('neighbours.links_label') }}" data-testid="neighbour-links">
                        @isset ($features['owner_notice'])
                            <a href="{{ route('building.parking.notify', $building) }}" class="btn btn-block" wire:navigate>
                                <x-lucide-bell-ring class="size-5" aria-hidden="true" /> {{ __('neighbours.notify.title') }}
                            </a>
                        @endisset
                        @isset ($features['problem_reports'])
                            <a href="{{ route('building.parking.report', $building) }}" class="btn btn-block" wire:navigate>
                                <x-lucide-triangle-alert class="size-5" aria-hidden="true" /> {{ __('neighbours.report.title') }}
                            </a>
                        @endisset
                        @isset ($features['guest_passes'])
                            <a href="{{ route('building.parking.guest-passes', $building) }}" class="btn btn-block" wire:navigate>
                                <x-lucide-ticket class="size-5" aria-hidden="true" /> {{ __('neighbours.pass.title') }}
                            </a>
                        @endisset
                    </nav>
                @endif

                <div class="banner text-sm" role="note">
                    <x-lucide-list-checks class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                    <p class="tnum">{{ __('parking.lookup.completeness', ['percent' => $completeness['percent']]) }}
                        <a href="{{ route('building.parking.progress', $building) }}" wire:navigate>{{ __('parking.lookup.completeness_more') }}</a></p>
                </div>
            @endif
        </div>
    @endif

    <livewire:parking.privacy-box context="lookup" />
</div>
