<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('house.log.title') }}</h1>
        <x-house.tabs :building="$building" active="log" />
        <p class="muted">{{ $section ? __('house.log.lead', ['n' => $section->number]) : __('house.log.lead_no_apartment') }}</p>
    </section>

    @if ($state === 'created')
        <x-ui.banner variant="info" icon="circle-check" data-testid="log-created">
            <p class="font-semibold">{{ __('house.log.thanks') }}</p>
            @if ($photoDropped)
                <p class="text-sm">{{ __('house.photo.unavailable') }}</p>
            @endif
        </x-ui.banner>
    @elseif ($state === 'limit')
        <x-ui.banner variant="warning" icon="hand">{{ __('house.log.limit') }}</x-ui.banner>
    @endif

    @if ($isPending)
        <x-ui.banner variant="info" icon="clock">{{ __('house.pending_read_only') }}</x-ui.banner>
    @endif

    @if ($canCreate && ! $showForm)
        <button type="button" wire:click="openForm" class="btn btn-primary btn-block" data-testid="log-new">
            <x-lucide-plus class="size-5" aria-hidden="true" /> {{ __('house.log.new') }}
        </button>
    @endif

    @if ($canCreate && $showForm)
        <section class="card stack" aria-labelledby="log-form-h">
            <h2 id="log-form-h" class="text-lg">{{ __('house.log.new') }}</h2>
            <form wire:submit="create" class="stack" novalidate>
                <fieldset class="stack">
                    <legend class="field-label">{{ __('house.log.kind') }}</legend>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ($kinds as $k)
                            <label class="choice min-h-14 p-3 font-semibold" data-testid="kind-{{ $k->value }}">
                                <input type="radio" name="kind" value="{{ $k->value }}" wire:model.live="kind" class="sr-only">
                                <x-dynamic-component :component="'lucide-'.$k->icon()" class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                                <span class="min-w-0">{{ $k->label() }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('kind') <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ $message }}</p> @enderror
                </fieldset>

                @if ($codeKind)
                    <x-ui.banner variant="warning" icon="key-round" data-testid="code-warning">
                        <p class="font-semibold">{{ __('house.log.code_title') }}</p>
                        <p class="text-sm">{{ __('house.log.code_body') }}</p>
                    </x-ui.banner>
                @endif

                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field id="log-floor" :label="__('house.request.floor')" :help="__('house.request.floor_help')" :error="$errors->first('floor')">
                        <input id="log-floor" type="number" inputmode="numeric" min="-2" max="40" wire:model="floor" class="input tnum" aria-describedby="log-floor-help">
                    </x-ui.field>
                    <x-ui.field id="log-when" :label="__('house.log.when')">
                        <input id="log-when" type="datetime-local" wire:model="occurredAt" class="input tnum" max="{{ now('Europe/Riga')->addMinutes(5)->format('Y-m-d\TH:i') }}">
                    </x-ui.field>
                </div>

                @unless ($codeKind)
                    <x-ui.field id="log-details" :label="__('house.log.details')" :help="__('house.log.details_help')" :error="$errors->first('details')">
                        <textarea id="log-details" rows="3" maxlength="500" class="input" wire:model="details" aria-describedby="log-details-help"></textarea>
                    </x-ui.field>

                    <x-house.photo-field :photo="$photo" :photo-error="$photoError" :rules="__('house.photo.rules_log')" />
                @endunless

                <x-ui.privacy-note>{{ __('house.log.privacy') }}</x-ui.privacy-note>

                <div class="grid gap-2 sm:grid-cols-2">
                    <button type="button" wire:click="closeForm" class="btn btn-block">{{ __('common.cancel') }}</button>
                    <button type="submit" class="btn btn-primary btn-block" data-requires-online wire:loading.attr="disabled" data-testid="log-submit">
                        <x-lucide-send class="size-5" aria-hidden="true" /> {{ __('house.log.submit') }}
                    </button>
                </div>
            </form>
        </section>
    @endif

    <section class="stack" aria-labelledby="log-open-h">
        <h2 id="log-open-h" class="text-lg">{{ __('house.log.open_title') }}</h2>
        @if ($open->isEmpty())
            <x-ui.empty-state :title="__('house.log.empty')" />
        @else
            <ul class="stack" data-testid="log-open">
                @foreach ($open as $e)
                    <li class="card stack" data-testid="log-{{ $e->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-3">
                                <x-dynamic-component :component="'lucide-'.$e->kind->icon()" class="size-7 shrink-0 text-(--color-accent)" aria-hidden="true" />
                                <div class="min-w-0">
                                    <h3 class="text-lg font-bold">{{ $e->kind->label() }}</h3>
                                    <p class="text-sm muted tnum">
                                        @if ($e->floor !== null){{ __('house.request.floor_n', ['n' => $e->floor]) }} · @endif<time datetime="{{ $e->occurred_at->toIso8601String() }}">{{ $e->occurred_at->setTimezone('Europe/Riga')->format('d.m.Y H:i') }}</time>
                                    </p>
                                </div>
                            </div>
                            <span class="chip chip-warning"><x-lucide-clock class="size-4" aria-hidden="true" /> {{ __('house.log.state.open') }}</span>
                        </div>
                        @if ($note = $e->publicNote())
                            <p class="text-sm"><x-lucide-megaphone class="inline size-4 align-[-2px] text-(--color-accent)" aria-hidden="true" /> {{ $note }}</p>
                        @endif
                        @if (isset($photos[$e->id]) && $e->photo_public)
                            <img src="{{ $photos[$e->id] }}" alt="{{ __('house.photo.alt_item') }}" class="max-h-72 w-full rounded-(--radius-md) object-contain" loading="lazy">
                        @endif
                        @if ((int) $e->created_by_user_id === $userId)
                            <p class="text-xs muted font-semibold">{{ __('house.log.mine_badge') }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($mine->isNotEmpty())
        <section class="card stack" aria-labelledby="log-mine-h">
            <h2 id="log-mine-h" class="text-lg">{{ __('house.log.mine_title') }}</h2>
            <ul>
                @foreach ($mine as $e)
                    <li class="list-row items-start">
                        <span class="min-w-0">
                            <span class="block font-semibold">{{ $e->kind->label() }}</span>
                            <time class="text-sm muted tnum" datetime="{{ $e->occurred_at->toIso8601String() }}">{{ $e->occurred_at->setTimezone('Europe/Riga')->format('d.m.Y H:i') }}</time>
                            @if ($e->details)
                                <span class="block text-sm [overflow-wrap:anywhere]">{{ $e->details }}</span>
                            @endif
                            @if (isset($photos[$e->id]))
                                <img src="{{ $photos[$e->id] }}" alt="{{ __('house.photo.alt') }}" class="mt-2 max-h-40 rounded-(--radius-sm) object-contain" loading="lazy">
                            @endif
                        </span>
                        <span class="chip text-xs {{ $e->isOpen() ? 'chip-warning' : 'chip-success' }}">{{ __('house.log.state.'.($e->isOpen() ? 'open' : 'resolved')) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <x-ui.privacy-note :title="__('house.log.how_title')">{{ __('house.log.how_body') }}</x-ui.privacy-note>
</div>
