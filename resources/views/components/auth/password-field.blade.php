@props(['id', 'label', 'autocomplete' => 'current-password', 'error' => null, 'help' => null])
{{-- Password input with a show/hide toggle (Alpine `revealToggle`, CSP-safe: the template references only properties).
     Extra attributes (name, wire:model, value …) go to the <input>. Mobile first: the toggle is a full 44 px target, an
     eye icon on a phone and "Rādīt / Slēpt" next to it from the `sm` width up. --}}
<div x-data="revealToggle" data-show-label="{{ __('auth.password.show') }}" data-hide-label="{{ __('auth.password.hide') }}">
    <x-ui.field :id="$id" :label="$label" :error="$error" :help="$help">
        <div class="flex items-stretch gap-2">
            <input id="{{ $id }}" x-bind:type="inputType" type="password" autocomplete="{{ $autocomplete }}"
                   maxlength="{{ \App\Auth\WeakPasswordRule::max() }}" autocapitalize="none" spellcheck="false"
                   @if ($error) aria-invalid="true" @endif
                   @if ($error || $help) aria-describedby="{{ trim(($help ? $id.'-help ' : '').($error ? $id.'-error' : '')) }}" @endif
                   {{ $attributes->merge(['class' => 'input min-w-0 flex-1']) }}>
            <button type="button" class="btn shrink-0" x-on:click="toggle" x-bind:aria-pressed="pressed" aria-pressed="false"
                    aria-controls="{{ $id }}" data-testid="{{ $id }}-toggle">
                <x-lucide-eye class="size-5" aria-hidden="true" x-show="hidden" />
                <x-lucide-eye-off class="size-5" aria-hidden="true" x-show="shown" x-cloak />
                {{-- Icon only on a phone (fits 320 px at 200 % text); the label stays the accessible name. --}}
                <span class="sr-only sm:not-sr-only" x-text="label">{{ __('auth.password.show') }}</span>
            </button>
        </div>
    </x-ui.field>
</div>
