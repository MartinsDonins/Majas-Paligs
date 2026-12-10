<div class="stack-lg">
    <a href="{{ route('building.info', $building) }}" class="btn-link inline-flex items-center gap-1" wire:navigate>
        <x-lucide-chevron-left class="size-4" aria-hidden="true" /> {{ __('common.back') }}
    </a>

    <article class="card stack" aria-labelledby="announcement-h" data-testid="announcement-detail">
        <div class="flex flex-wrap items-center gap-2">
            <span class="chip chip-accent">
                <x-dynamic-component :component="'lucide-'.$announcement->category->icon()" class="size-4" aria-hidden="true" /> {{ $announcement->category->label() }}
            </span>
            <x-comms.scope-chip :section="$announcement->section" />
        </div>
        <h1 id="announcement-h" class="text-2xl">{{ $title }}</h1>
        <x-comms.plain-text :text="$body" />
        <p class="text-sm muted tnum">
            {{ __('comms.detail.published', ['date' => ($announcement->published_at ?? $announcement->updated_at)->setTimezone('Europe/Riga')->format('d.m.Y H:i')]) }}
            @if ($announcement->expires_at)
                · {{ __('comms.board.valid_until', ['date' => $announcement->expires_at->setTimezone('Europe/Riga')->format('d.m.Y')]) }}
            @endif
        </p>
        @if ($canSeeCount)
            {{-- Read receipts as a number only — never who. --}}
            <p class="chip tnum" data-testid="read-count">
                <x-lucide-eye class="size-4" aria-hidden="true" />
                {{ trans_choice('comms.detail.reads', $announcement->readCount(), ['count' => $announcement->readCount()]) }}
            </p>
        @endif
    </article>

    <x-ui.privacy-note>{{ __('comms.detail.privacy') }}</x-ui.privacy-note>
</div>
