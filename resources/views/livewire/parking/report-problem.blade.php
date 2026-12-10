<div class="stack-lg">
    <section class="stack">
        <a href="{{ route('building.parking', $building) }}" class="text-sm" wire:navigate>
            <x-lucide-arrow-left class="inline size-4" aria-hidden="true" /> {{ __('parking.lookup.title') }}
        </a>
        <h1 class="page-title">{{ __('neighbours.report.title') }}</h1>
        <p class="muted">{{ __('neighbours.report.intro') }}</p>
    </section>

    @if (! $canReport)
        <x-ui.banner variant="info" icon="clock">{{ __('parking.pending_read_only') }}</x-ui.banner>
    @elseif ($state === 'submitted')
        {{-- Always the same neutral confirmation — never "reģistrēts" / "nav reģistrēts". --}}
        <section class="card stack text-center" role="status" data-testid="report-result">
            <x-lucide-send class="mx-auto size-12 text-(--color-accent)" aria-hidden="true" />
            <p class="text-xl font-bold">{{ __('neighbours.report.thanks') }}</p>
            @if ($photoDropped)
                <p class="muted">{{ __('parking.sighting.photo_unavailable') }}</p>
            @endif
            <button type="button" wire:click="again" class="btn btn-primary btn-block">{{ __('heating.report.ok') }}</button>
        </section>
    @elseif ($state === 'limit')
        <x-ui.banner variant="warning" icon="hand">{{ __('neighbours.report.limit') }}</x-ui.banner>
    @else
        <section class="card stack" aria-labelledby="report-h">
            <h2 id="report-h" class="sr-only">{{ __('neighbours.report.title') }}</h2>

            @if ($retryAfter)
                <x-parking.retry :seconds="$retryAfter" />
            @endif

            <form x-data="plateForm" data-method="submit" data-keep="1" x-on:submit="submit" class="stack" novalidate>
                <x-ui.plate-input id="report-plate" :error="$state === 'invalid' ? __('parking.plate.invalid') : null" />

                <fieldset class="stack">
                    <legend class="field-label">{{ __('neighbours.report.category') }}</legend>
                    <div class="reason-chips" data-testid="report-categories">
                        @foreach ($categories as $c)
                            <button type="button" wire:click="setCategory('{{ $c->value }}')" aria-pressed="{{ $category === $c->value ? 'true' : 'false' }}"
                                    data-category="{{ $c->value }}">
                                {{ $c->label() }}
                            </button>
                        @endforeach
                    </div>
                    @if ($state === 'no_category')
                        <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.report.pick_category') }}</p>
                    @endif
                </fieldset>

                <x-ui.field id="report-place" :label="__('neighbours.report.place')" :help="__('neighbours.report.place_help')"
                            :error="$textError ? __('neighbours.text_error.'.$textError) : null">
                    <input id="report-place" type="text" wire:model="place" class="input" maxlength="120" autocomplete="off" data-testid="report-place"
                           aria-describedby="report-place-help{{ $textError ? ' report-place-error' : '' }}" @if ($textError) aria-invalid="true" @endif>
                </x-ui.field>

                <div x-data="photoCapture" class="stack">
                    <p class="field-label">{{ __('parking.sighting.photo') }}</p>
                    <input type="file" accept="image/*" capture="environment" class="sr-only" x-ref="camera" x-on:change="onChange" tabindex="-1" aria-label="{{ __('parking.sighting.photo_take') }}">
                    <input type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif" class="sr-only" x-ref="file" x-on:change="onChange" tabindex="-1" aria-label="{{ __('parking.sighting.photo_pick') }}">
                    @if ($photo)
                        <div class="banner" role="status">
                            <x-lucide-image class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" />
                            <p class="flex-1">{{ __('parking.sighting.photo_ready') }}</p>
                            <button type="button" wire:click="removePhoto" class="btn">{{ __('parking.sighting.photo_remove') }}</button>
                        </div>
                    @else
                        <div class="grid gap-2 sm:grid-cols-2">
                            <button type="button" x-on:click="pickCamera" class="btn btn-block"><x-lucide-camera class="size-5" aria-hidden="true" /> {{ __('parking.sighting.photo_take') }}</button>
                            <button type="button" x-on:click="pickFile" class="btn btn-block"><x-lucide-image-plus class="size-5" aria-hidden="true" /> {{ __('parking.sighting.photo_pick') }}</button>
                        </div>
                    @endif
                    <p x-show="isWorking" x-cloak class="text-sm muted" role="status">{{ __('parking.sighting.photo_working') }}</p>
                    <p x-show="isError" x-cloak class="field-error" role="alert">{{ __('parking.sighting.photo_error.format') }}</p>
                    @if ($photoError)
                        <p class="field-error" role="alert"><x-lucide-circle-alert class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('parking.sighting.photo_error.'.$photoError) }}</p>
                    @endif
                    <p class="text-sm muted">{{ __('neighbours.report.photo_rules') }}</p>
                </div>

                <button type="submit" class="btn btn-primary btn-block" data-requires-online wire:loading.attr="disabled">
                    <x-lucide-send class="size-5" aria-hidden="true" /> {{ __('neighbours.report.submit') }}
                </button>
            </form>

            <p class="flex items-start gap-2 text-sm muted">
                <x-lucide-lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" /> {{ __('neighbours.report.privacy') }}
            </p>
        </section>
    @endif

    @if ($mine->isNotEmpty())
        <section class="card stack" aria-labelledby="my-reports-h" data-testid="my-reports">
            <h2 id="my-reports-h" class="text-lg">{{ __('neighbours.report.mine') }}</h2>
            <ul>
                @foreach ($mine as $row)
                    @if ($row->report)
                        <li class="list-row">
                            <span>
                                <span class="block font-semibold">{{ $row->report->category->label() }}</span>
                                <time class="text-sm muted tnum" datetime="{{ $row->created_at->toIso8601String() }}">{{ $row->created_at->timezone('Europe/Riga')->format('d.m.Y H:i') }}</time>
                            </span>
                            <span class="chip text-xs">{{ __('neighbours.report.state.'.$row->report->reporterState()) }}</span>
                        </li>
                    @endif
                @endforeach
            </ul>
        </section>
    @endif
</div>
