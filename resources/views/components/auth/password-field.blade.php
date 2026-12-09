@props(['id', 'label', 'autocomplete' => 'current-password', 'error' => null, 'help' => null])
{{-- Password input with a "Rādīt / Slēpt" toggle (Alpine `revealToggle`, CSP-safe: the template references only
     properties). Extra attributes (name, wire:model, value …) go to the <input>. The toggle sits under the field as a
     48 px text button — the same pattern as the PIN pad: never icon-only (DESIGN-SYSTEM §10), and it fits 320 px at
     200 % text. --}}
<div x-data="revealToggle" data-show-label="{{ __('auth.password.show') }}" data-hide-label="{{ __('auth.password.hide') }}" class="flex flex-col gap-1">
    <x-ui.field :id="$id" :label="$label" :error="$error" :help="$help">
        <input id="{{ $id }}" x-bind:type="inputType" type="password" autocomplete="{{ $autocomplete }}"
               maxlength="{{ \App\Auth\WeakPasswordRule::max() }}" autocapitalize="none" spellcheck="false"
               @if ($error) aria-invalid="true" @endif
               @if ($error || $help) aria-describedby="{{ trim(($help ? $id.'-help ' : '').($error ? $id.'-error' : '')) }}" @endif
               {{ $attributes->merge(['class' => 'input']) }}>
    </x-ui.field>
    <button type="button" class="btn-link self-start" x-on:click="toggle" x-bind:aria-pressed="pressed" aria-pressed="false"
            aria-controls="{{ $id }}" data-testid="{{ $id }}-toggle">
        <x-lucide-eye class="inline size-4" aria-hidden="true" x-show="hidden" />
        <x-lucide-eye-off class="inline size-4" aria-hidden="true" x-show="shown" x-cloak />
        <span x-text="label">{{ __('auth.password.show') }}</span>
    </button>
</div>
