<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('house.request.title') }}</h1>
        <x-house.tabs :building="$building" active="requests" />
        <p class="muted">{{ __('house.request.lead') }}</p>
    </section>

    @if ($state === 'created')
        <section class="card stack text-center" role="status" data-testid="request-created">
            <x-lucide-circle-check class="mx-auto size-12 text-(--color-success)" aria-hidden="true" />
            <p class="text-xl font-bold">{{ __('house.request.thanks') }}</p>
            <p class="muted">{{ __('house.request.thanks_body') }}</p>
            @if ($photoDropped)
                <p class="muted">{{ __('house.photo.unavailable') }}</p>
            @endif
            @if ($createdRequest)
                <a href="{{ route('building.request', [$building, $createdRequest]) }}" wire:navigate class="btn btn-primary btn-block">{{ __('house.request.open_created') }}</a>
            @endif
        </section>
    @elseif ($state === 'limit')
        <x-ui.banner variant="warning" icon="hand">{{ __('house.request.limit') }}</x-ui.banner>
    @endif

    @if ($isPending)
        <x-ui.banner variant="info" icon="clock">{{ __('house.pending_read_only') }}</x-ui.banner>
    @endif

    @if ($canCreate && ! $showForm)
        <button type="button" wire:click="openForm" class="btn btn-primary btn-block" data-testid="request-new">
            <x-lucide-plus class="size-5" aria-hidden="true" /> {{ __('house.request.new') }}
        </button>
    @endif

    @if ($canCreate && $showForm)
        <section class="card stack" aria-labelledby="request-form-h">
            <h2 id="request-form-h" class="text-lg">{{ __('house.request.new') }}</h2>
            <p class="text-sm muted">{{ __('house.request.own_stairwell', ['n' => $apartment?->section?->number]) }}</p>

            <form wire:submit="create" class="stack" novalidate>
                <fieldset class="stack">
                    <legend class="field-label">{{ __('house.request.category') }}</legend>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach ($categories as $c)
                            <label class="choice min-h-14 p-3 font-semibold" data-testid="category-{{ $c->value }}">
                                <input type="radio" name="category" value="{{ $c->value }}" wire:model.live="category" class="sr-only">
                                <x-dynamic-component :component="'lucide-'.$c->icon()" class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                                <span class="min-w-0">{{ $c->label() }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('category') <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ $message }}</p> @enderror
                </fieldset>

                @if ($similar->isNotEmpty())
                    <section class="stack" aria-labelledby="similar-h" data-testid="similar">
                        <h3 id="similar-h" class="font-bold">{{ __('house.request.similar_title') }}</h3>
                        <p class="text-sm muted">{{ __('house.request.similar_body') }}</p>
                        <ul class="stack">
                            @foreach ($similar as $s)
                                <x-house.request-card :building="$building" :request="$s" :count="$counts[$s->id] ?? 0"
                                                      :supported="in_array($s->id, $supported, true)" :can-support="$canCreate" />
                            @endforeach
                        </ul>
                    </section>
                @endif

                @if ($category === 'door_code')
                    <x-ui.banner variant="warning" icon="key-round" data-testid="no-code-warning">{{ __('house.request.no_code_hint') }}</x-ui.banner>
                @endif

                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field id="request-place" :label="__('house.request.place')" :error="$errors->first('place')">
                        <select id="request-place" wire:model="place" class="input">
                            <option value="">{{ __('house.request.place_none') }}</option>
                            @foreach ($places as $p)
                                <option value="{{ $p->value }}">{{ $p->label() }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.field id="request-floor" :label="__('house.request.floor')" :help="__('house.request.floor_help')" :error="$errors->first('floor')">
                        <input id="request-floor" type="number" inputmode="numeric" min="-2" max="40" wire:model="floor" class="input tnum" aria-describedby="request-floor-help">
                    </x-ui.field>
                </div>

                <x-ui.field id="request-details" :label="__('house.request.details')" :help="__('house.request.details_help')" :error="$errors->first('details')">
                    <textarea id="request-details" rows="3" maxlength="500" class="input" wire:model="details" aria-describedby="request-details-help"></textarea>
                </x-ui.field>

                <x-house.photo-field :photo="$photo" :photo-error="$photoError" :rules="__('house.photo.rules_request')" />

                <x-ui.privacy-note>{{ __('house.request.privacy') }}</x-ui.privacy-note>

                <div class="grid gap-2 sm:grid-cols-2">
                    <button type="button" wire:click="closeForm" class="btn btn-block">{{ __('common.cancel') }}</button>
                    <button type="submit" class="btn btn-primary btn-block" data-requires-online wire:loading.attr="disabled" data-testid="request-submit">
                        <x-lucide-send class="size-5" aria-hidden="true" /> {{ __('house.request.submit') }}
                    </button>
                </div>
            </form>
        </section>
    @endif

    <section class="stack" aria-labelledby="request-list-h">
        <h2 id="request-list-h" class="sr-only">{{ __('house.request.list') }}</h2>
        <div class="segmented" role="group" aria-label="{{ __('house.request.filter_label') }}">
            @foreach (['open', 'mine', 'closed'] as $f)
                <button type="button" wire:click="showFilter('{{ $f }}')" aria-pressed="{{ $filter === $f ? 'true' : 'false' }}">{{ __('house.request.filter.'.$f) }}</button>
            @endforeach
        </div>

        @if ($requests->isEmpty())
            <x-ui.empty-state :title="__('house.request.empty.'.$filter)" />
        @else
            <ul class="stack" data-testid="request-list">
                @foreach ($requests as $r)
                    <x-house.request-card :building="$building" :request="$r" :count="$counts[$r->id] ?? 0" :supported="in_array($r->id, $supported, true)"
                                          :mine="(int) $r->created_by_user_id === $userId" :can-support="$canCreate" />
                @endforeach
            </ul>
        @endif
    </section>

    <x-ui.privacy-note :title="__('house.request.how_title')">{{ __('house.request.how_body') }}</x-ui.privacy-note>
</div>
