@props(['building', 'request', 'count' => 0, 'supported' => false, 'mine' => false, 'canSupport' => false, 'link' => true])
{{-- One request as residents see it: category, stairwell, place, status, "Pieteikts RNP · Nr." and the APARTMENT COUNT
     (never who). The staff note is the only free text shown to everyone. --}}
<li class="card stack" data-testid="request-{{ $request->id }}">
    <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="flex min-w-0 items-center gap-3">
            <x-dynamic-component :component="'lucide-'.$request->category->icon()" class="size-7 shrink-0 text-(--color-accent)" aria-hidden="true" />
            <div class="min-w-0">
                <h3 class="text-lg font-bold">
                    @if ($link)
                        <a href="{{ route('building.request', [$building, $request->id]) }}" wire:navigate class="text-(--color-fg)">{{ $request->category->label() }}</a>
                    @else
                        {{ $request->category->label() }}
                    @endif
                </h3>
                <p class="text-sm muted">
                    {{ $request->section ? __('house.request.stairwell', ['n' => $request->section->number]) : __('house.request.whole_house') }}@if ($request->place) · {{ $request->place->label() }}@endif @if ($request->floor !== null) · {{ __('house.request.floor_n', ['n' => $request->floor]) }}@endif
                </p>
            </div>
        </div>
        <span class="chip {{ $request->status->chip() }}">
            <x-dynamic-component :component="'lucide-'.$request->status->icon()" class="size-4" aria-hidden="true" />
            {{ $request->status->label() }}
        </span>
    </div>

    @if ($request->manager_ref && $request->reported_at)
        <p class="text-sm"><x-lucide-send class="inline size-4 align-[-2px] text-(--color-accent)" aria-hidden="true" />
            {{ __('house.request.reported_line', ['manager' => $building->manager_name ?: __('house.request.manager'), 'date' => $request->reported_at->format('d.m.Y'), 'ref' => $request->manager_ref]) }}</p>
    @endif

    @if ($note = $request->publicNote())
        <p class="text-sm"><x-lucide-megaphone class="inline size-4 align-[-2px] text-(--color-accent)" aria-hidden="true" /> {{ $note }}</p>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm font-semibold tnum" data-testid="support-count">{{ \App\Support\Copy::count('house.request.affected', $count) }}</p>
        <span class="text-xs muted tnum">{{ __('house.request.since', ['date' => $request->created_at->setTimezone('Europe/Riga')->format('d.m.Y')]) }}@if ($mine) · <span class="font-semibold">{{ __('house.request.mine') }}</span>@endif</span>
    </div>

    @if ($request->is_open)
        @if ($supported)
            <p class="banner text-sm" role="status"><x-lucide-circle-check class="size-5 shrink-0 text-(--color-success)" aria-hidden="true" /> {{ __('house.request.supported') }}</p>
        @elseif ($canSupport)
            <button type="button" wire:click="support('{{ $request->id }}')" class="btn btn-block" data-requires-online wire:loading.attr="disabled" data-testid="support-{{ $request->id }}">
                <x-lucide-hand class="size-5" aria-hidden="true" /> {{ __('house.request.support') }}
            </button>
        @endif
    @endif
</li>
