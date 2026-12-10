@php($locale = app()->getLocale())
<article class="card stack" id="e-{{ $e->id }}" data-testid="event-{{ $e->id }}">
    <div class="flex flex-wrap items-center gap-2">
        <span class="chip chip-accent">
            <x-dynamic-component :component="'lucide-'.$e->kind->icon()" class="size-4" aria-hidden="true" /> {{ $e->kind->label() }}
        </span>
        <x-comms.scope-chip :section="$e->section" />
    </div>
    <h3 class="text-lg font-bold">{{ $e->getTranslation('title', $locale) }}</h3>
    <p class="text-sm font-semibold tnum">
        <x-lucide-clock class="inline size-4 align-[-2px]" aria-hidden="true" />
        {{ $e->starts_at->setTimezone('Europe/Riga')->format('d.m.Y H:i') }}@if ($e->ends_at) – {{ $e->ends_at->setTimezone('Europe/Riga')->isSameDay($e->starts_at->setTimezone('Europe/Riga')) ? $e->ends_at->setTimezone('Europe/Riga')->format('H:i') : $e->ends_at->setTimezone('Europe/Riga')->format('d.m.Y H:i') }}@endif
    </p>
    @if ($e->body)
        <x-comms.plain-text :text="$e->getTranslation('body', $locale)" class="text-sm" />
    @endif
    @if ($e->link_url)
        <a href="{{ $e->link_url }}" rel="noopener noreferrer" target="_blank" class="inline-flex items-center gap-1 text-sm font-semibold">
            <x-lucide-external-link class="size-4" aria-hidden="true" /> {{ $e->kind->value === 'bis_vote' ? __('comms.calendar.open_bis') : __('comms.calendar.open_link') }}
        </a>
    @endif
    @if ($e->remind_at && ! $e->reminded_at)
        <p class="text-sm muted"><x-lucide-bell class="inline size-4 align-[-2px]" aria-hidden="true" /> {{ __('comms.calendar.reminder', ['date' => $e->remind_at->setTimezone('Europe/Riga')->format('d.m. H:i')]) }}</p>
    @endif
</article>
