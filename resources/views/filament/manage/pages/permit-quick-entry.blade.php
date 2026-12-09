<x-filament-panels::page>
    @php($missing = $this->gateMissing())

    @if ($missing !== null)
        {{-- Below parking gate L1: nothing can be stored, so there is no form at all — only what is missing. --}}
        <x-filament::section :heading="__('parking.quick.gate.title')" icon="heroicon-o-lock-closed" data-testid="quick-gate-closed">
            <p class="text-sm">{{ __('parking.quick.gate.lead') }}</p>
            @if ($missing !== [])
                <p class="mt-3 text-sm font-semibold">{{ __('import.gate.missing') }}</p>
                <ul class="mt-1 list-disc ps-5 text-sm">
                    @foreach ($missing as $label)
                        <li>{{ $label }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="mt-4">
                <x-filament::button tag="a" :href="$this->wizardUrl()" icon="heroicon-o-arrow-right">{{ __('import.gate.open_wizard') }}</x-filament::button>
            </div>
        </x-filament::section>
    @else
        @php($warnings = $this->warnings())
        <x-filament::section :description="__('parking.quick.lead')" data-testid="quick-entry">
            {{-- Enter in any field saves; the number field gets the focus back for the next paper permit.
                 Enter is handled explicitly: the browser's implicit submit is skipped while the submit button is disabled
                 by a running live-warning request (typing fast: apartment → Enter), and $wire.save() queues behind it.
                 novalidate: the server validates (Filament). --}}
            <form wire:submit="save" class="grid gap-6" novalidate
                  x-data
                  x-on:keydown.enter="if ($event.target.tagName === 'INPUT') { $event.preventDefault(); $wire.save() }"
                  x-on:quick-entry-saved.window="$nextTick(() => document.querySelector('[data-testid=quick-number]')?.focus())">
                {{ $this->form }}

                @if ($warnings['errors'] !== [] || $warnings['notes'] !== [])
                    <div class="grid gap-2" role="status" aria-live="polite" data-testid="quick-warnings">
                        @foreach ($warnings['errors'] as $code)
                            <p class="flex items-start gap-2 rounded-lg bg-danger-50 px-3 py-2 text-sm font-medium text-danger-700 dark:bg-danger-950 dark:text-danger-300" data-code="{{ $code }}">
                                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-5 shrink-0" /> {{ __('parking.quick.warn.'.$code) }}
                            </p>
                        @endforeach
                        @foreach ($warnings['notes'] as $code)
                            <p class="flex items-start gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300" data-code="{{ $code }}">
                                <x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 size-5 shrink-0" /> {{ __('parking.quick.warn.'.$code) }}
                            </p>
                        @endforeach
                    </div>
                @endif

                <div class="flex flex-wrap items-center gap-3">
                    <x-filament::button type="submit" size="lg" icon="heroicon-o-check" data-testid="quick-save">
                        {{ __('parking.quick.save') }}
                    </x-filament::button>
                    <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('parking.quick.enter_hint') }}</span>
                    <x-filament::link :href="$this->permitsUrl()" icon="heroicon-o-list-bullet" class="ms-auto">{{ __('parking.quick.to_list') }}</x-filament::link>
                </div>
            </form>
        </x-filament::section>

        @if ($savedCount > 0)
            <p class="text-sm text-gray-600 dark:text-gray-300" data-testid="quick-saved" role="status">
                {{ trans_choice('parking.quick.saved_count', $savedCount, ['count' => $savedCount]) }} · {{ $lastSaved }}
            </p>
        @endif

        <x-filament::section :heading="__('parking.quick.privacy_title')" icon="heroicon-o-lock-closed" collapsible collapsed>
            <p class="text-sm">{{ __('parking.quick.privacy') }}</p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
