<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('comms.settings_page.title') }}</h1>
        @if ($building->settings->commsEnabled())
            <x-comms.tabs :building="$building" active="notifications" />
        @endif
    </section>

    {{-- This phone: explicit button, never a permission prompt on page load. States are decided in the browser
         (support, iOS home-screen install, permission, existing subscription) by the `pushOptIn` Alpine component. --}}
    <section class="card stack" aria-labelledby="push-h" data-testid="push-card">
        <h2 id="push-h" class="text-lg">{{ __('comms.push.title') }}</h2>
        @if (! $houseUsesPush)
            <p data-testid="push-house-off">{{ __('comms.push.house_off') }}</p>
        @elseif (! $serverReady)
            <p data-testid="push-server-off">{{ __('comms.push.unavailable') }}</p>
        @else
            <div x-data="pushOptIn" data-vapid-key="{{ $vapidKey }}" class="stack" wire:ignore.self>
                <p x-show="isChecking">{{ __('comms.push.checking') }}</p>
                <p x-show="isUnsupported" x-cloak data-testid="push-unsupported">{{ __('comms.push.unsupported') }}</p>
                <p x-show="needsInstall" x-cloak data-testid="push-install">{{ __('comms.push.ios_install') }}</p>
                <p x-show="isDenied" x-cloak data-testid="push-denied">{{ __('comms.push.denied') }}</p>
                <div x-show="isOff" x-cloak class="stack">
                    <p>{{ __('comms.push.explain') }}</p>
                    <button type="button" class="btn btn-primary btn-block" x-on:click="enable" x-bind:disabled="busy" data-testid="push-enable">
                        <x-lucide-bell-ring class="size-5" aria-hidden="true" /> {{ __('comms.push.enable') }}
                    </button>
                </div>
                <div x-show="isOn" x-cloak class="stack">
                    <p class="font-semibold text-(--color-success)" data-testid="push-on"><x-lucide-circle-check class="inline size-5 align-[-4px]" aria-hidden="true" /> {{ __('comms.push.on_here') }}</p>
                    <button type="button" class="btn btn-block" x-on:click="disable" x-bind:disabled="busy" data-testid="push-disable">
                        <x-lucide-bell-off class="size-5" aria-hidden="true" /> {{ __('comms.push.disable') }}
                    </button>
                </div>
                <p x-show="failed" x-cloak class="field-error" role="alert">{{ __('comms.push.subscribe_failed') }}</p>
            </div>
        @endif
        @error('push') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        <x-ui.privacy-note>{{ __('comms.push.privacy') }}</x-ui.privacy-note>
    </section>

    <form wire:submit="save" class="card stack" aria-labelledby="prefs-h" data-testid="push-prefs">
        <h2 id="prefs-h" class="text-lg">{{ __('comms.settings_page.what') }}</h2>
        <p class="text-sm muted">{{ __('comms.settings_page.what_help') }}</p>
        @foreach ($allCategories as $cat)
            <label class="choice font-normal">
                <input type="checkbox" wire:model="categories" value="{{ $cat->value }}" class="size-5 accent-(--color-accent)" data-testid="cat-{{ $cat->value }}">
                <span>{{ $cat->label() }}</span>
            </label>
        @endforeach

        <h2 class="text-lg">{{ __('comms.settings_page.quiet') }}</h2>
        <label class="choice font-normal">
            <input type="checkbox" wire:model.live="quiet" class="size-5 accent-(--color-accent)" data-testid="quiet">
            <span>{{ __('comms.settings_page.quiet_on') }}</span>
        </label>
        @if ($quiet)
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field id="quiet-from" :label="__('comms.settings_page.quiet_from')" :error="$errors->first('quietFrom')">
                    <input id="quiet-from" type="time" class="input tnum" wire:model="quietFrom" step="900">
                </x-ui.field>
                <x-ui.field id="quiet-to" :label="__('comms.settings_page.quiet_to')" :error="$errors->first('quietTo')">
                    <input id="quiet-to" type="time" class="input tnum" wire:model="quietTo" step="900">
                </x-ui.field>
            </div>
            <p class="text-sm muted">{{ __('comms.settings_page.quiet_help') }}</p>
        @endif

        @if ($hasEmail)
            <h2 class="text-lg">{{ __('comms.settings_page.email') }}</h2>
            <label class="choice font-normal">
                <input type="checkbox" wire:model="emailDigest" class="size-5 accent-(--color-accent)" data-testid="email-digest">
                <span>{{ __('comms.settings_page.email_digest') }}</span>
            </label>
        @endif

        <button type="submit" class="btn btn-primary btn-block" wire:loading.attr="disabled" data-testid="prefs-save">{{ __('comms.settings_page.save') }}</button>
        @if ($status)
            <p role="status" class="font-semibold text-(--color-success)" data-testid="prefs-status">{{ $status }}</p>
        @endif
    </form>

    @if ($devices->isNotEmpty())
        <section class="card stack" aria-labelledby="devices-h" data-testid="push-devices">
            <h2 id="devices-h" class="text-lg">{{ __('comms.push.devices') }}</h2>
            <ul class="stack">
                @foreach ($devices as $d)
                    <li class="flex flex-wrap items-center justify-between gap-2">
                        <span class="flex items-center gap-2">
                            <x-lucide-smartphone class="size-5 shrink-0" aria-hidden="true" />
                            <span>{{ $d->device_label ?? __('comms.push.device') }} · <span class="tnum muted">{{ $d->created_at->setTimezone('Europe/Riga')->format('d.m.Y') }}</span></span>
                        </span>
                        <button type="button" class="btn btn-danger" wire:click="removeDevice({{ $d->id }})" wire:confirm="{{ __('comms.push.remove_confirm') }}">
                            <x-lucide-trash-2 class="size-5" aria-hidden="true" /> {{ __('comms.push.remove') }}
                        </button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
