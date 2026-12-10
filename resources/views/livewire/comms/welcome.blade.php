<div class="stack-lg">
    <a href="{{ route('building.info', $building) }}" class="btn-link inline-flex items-center gap-1" wire:navigate>
        <x-lucide-chevron-left class="size-4" aria-hidden="true" /> {{ __('common.back') }}
    </a>

    <article class="card stack" aria-labelledby="welcome-h" data-testid="welcome-page">
        <div class="flex items-center gap-3">
            <x-lucide-hand-heart class="size-8 shrink-0 text-(--color-accent)" aria-hidden="true" />
            <h1 id="welcome-h" class="text-2xl">{{ $title }}</h1>
        </div>
        @if ($body)
            <x-comms.plain-text :text="$body" />
        @else
            <p data-testid="welcome-empty">{{ __('comms.welcome.empty') }}</p>
        @endif
    </article>

    {{-- Fixed facts about the app that every newcomer should know (same in every house). --}}
    <section class="card stack" aria-labelledby="welcome-app-h">
        <h2 id="welcome-app-h" class="text-lg">{{ __('comms.welcome.app_title') }}</h2>
        <ul class="stack text-sm">
            <li class="flex gap-2"><x-lucide-megaphone class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" /> {{ __('comms.welcome.app_board') }}</li>
            <li class="flex gap-2"><x-lucide-droplet-off class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" /> {{ __('comms.welcome.app_outage') }}</li>
            <li class="flex gap-2"><x-lucide-lock class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" /> {{ __('comms.welcome.app_codes') }}</li>
            <li class="flex gap-2"><x-lucide-vote class="size-5 shrink-0 text-(--color-accent)" aria-hidden="true" /> {{ __('comms.welcome.app_bis') }}</li>
        </ul>
    </section>

    @if ($canEdit)
        <a href="{{ $editUrl }}" class="btn btn-block" data-testid="welcome-edit">
            <x-lucide-pencil class="size-5" aria-hidden="true" /> {{ __('comms.welcome.edit') }}
        </a>
    @endif
</div>
