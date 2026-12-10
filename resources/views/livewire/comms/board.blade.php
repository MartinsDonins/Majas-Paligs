<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('comms.board.title') }}</h1>
        <x-comms.tabs :building="$building" active="info" />
    </section>

    <a href="{{ route('building.info.welcome', $building) }}" class="card flex items-center justify-between gap-3 no-underline text-(--color-fg)" wire:navigate data-testid="welcome-card">
        <span class="flex items-center gap-3">
            <x-lucide-hand-heart class="size-6 shrink-0 text-(--color-accent)" aria-hidden="true" />
            <span>
                <span class="block font-semibold">{{ __('comms.welcome.title') }}</span>
                <span class="block text-sm muted">{{ __('comms.welcome.teaser') }}</span>
            </span>
        </span>
        <x-lucide-chevron-right class="size-5 shrink-0" aria-hidden="true" />
    </a>

    @if ($announcements->isEmpty())
        <x-ui.empty-state :title="__('comms.board.empty')" />
    @else
        <ul class="stack" aria-label="{{ __('comms.board.list') }}" data-testid="announcements">
            @foreach ($announcements as $a)
                @php($isNew = ! isset($read[$a->id]))
                <li>
                    <a href="{{ route('building.info.show', [$building, $a->id]) }}" class="card stack no-underline text-(--color-fg)" wire:navigate data-testid="announcement-{{ $a->id }}">
                        <span class="flex flex-wrap items-center gap-2">
                            <span class="chip chip-accent">
                                <x-dynamic-component :component="'lucide-'.$a->category->icon()" class="size-4" aria-hidden="true" /> {{ $a->category->label() }}
                            </span>
                            <x-comms.scope-chip :section="$a->section" />
                            @if ($a->pinned)
                                <span class="chip"><x-lucide-pin class="size-4" aria-hidden="true" /> {{ __('comms.board.pinned') }}</span>
                            @endif
                            @if ($isNew)
                                <span class="chip chip-warning" data-testid="new-mark"><x-lucide-circle-dot class="size-4" aria-hidden="true" /> {{ __('comms.board.new') }}</span>
                            @endif
                        </span>
                        <span class="block text-lg font-bold">{{ $a->getTranslation('title', app()->getLocale()) }}</span>
                        <span class="block text-sm muted line-clamp-2">{{ \Illuminate\Support\Str::limit($a->getTranslation('body', app()->getLocale()), 160) }}</span>
                        <span class="block text-sm muted tnum">{{ $a->published_at?->setTimezone('Europe/Riga')->format('d.m.Y H:i') }}@if ($a->expires_at) · {{ __('comms.board.valid_until', ['date' => $a->expires_at->setTimezone('Europe/Riga')->format('d.m.Y')]) }}@endif</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    <p class="text-sm muted">{{ __('comms.board.official_note') }}</p>
    @if ($canManage)
        <a href="{{ url('/admin/b/'.$building->slug.'/announcements') }}" class="btn btn-block">
            <x-lucide-pencil class="size-5" aria-hidden="true" /> {{ __('comms.board.manage') }}
        </a>
    @endif
</div>
