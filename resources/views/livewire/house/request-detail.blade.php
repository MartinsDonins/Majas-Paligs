<div class="stack-lg">
    <a href="{{ route('building.requests', $building) }}" class="btn-link inline-flex items-center gap-1" wire:navigate>
        <x-lucide-chevron-left class="size-4" aria-hidden="true" /> {{ __('house.request.back') }}
    </a>

    <ul class="stack">
        <x-house.request-card :building="$building" :request="$request" :count="$count" :supported="$supported" :mine="$mine"
                              :can-support="$canSupport" :link="false" />
    </ul>

    <section class="card stack" aria-labelledby="timeline-h">
        <h2 id="timeline-h" class="text-lg">{{ __('house.request.timeline') }}</h2>
        <ol class="stack text-sm" data-testid="timeline">
            <li class="flex items-center gap-2"><x-lucide-circle-dot class="size-4 shrink-0" aria-hidden="true" />
                <span>{{ __('house.request.step.created', ['date' => $request->created_at->setTimezone('Europe/Riga')->format('d.m.Y')]) }}</span></li>
            @if ($request->reported_at)
                <li class="flex items-center gap-2"><x-lucide-send class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ __('house.request.step.reported', ['date' => $request->reported_at->format('d.m.Y'), 'ref' => $request->manager_ref]) }}</span></li>
            @endif
            @if ($request->status->value === 'in_progress')
                <li class="flex items-center gap-2"><x-lucide-wrench class="size-4 shrink-0" aria-hidden="true" /><span>{{ __('house.request.step.in_progress') }}</span></li>
            @endif
            @if ($request->resolved_at)
                <li class="flex items-center gap-2"><x-dynamic-component :component="'lucide-'.$request->status->icon()" class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ __('house.request.step.'.$request->status->value, ['date' => $request->resolved_at->setTimezone('Europe/Riga')->format('d.m.Y')]) }}</span></li>
            @endif
        </ol>
    </section>

    @if ($details !== null || $photoUrl !== null)
        <section class="card stack" aria-labelledby="private-h" data-testid="private-details">
            <h2 id="private-h" class="flex items-center gap-2 text-lg"><x-lucide-lock class="size-5 text-(--color-accent)" aria-hidden="true" /> {{ __('house.request.private_title') }}</h2>
            @if ($details !== null)
                <p class="[overflow-wrap:anywhere]">{{ $details }}</p>
            @endif
            @if ($photoUrl !== null)
                <img src="{{ $photoUrl }}" alt="{{ __('house.photo.alt') }}" class="max-h-96 w-full rounded-(--radius-md) object-contain" loading="lazy">
            @endif
            <p class="text-sm muted">{{ __('house.request.private_note') }}</p>
        </section>
    @endif

    <div class="banner text-sm">
        <x-lucide-siren class="size-5 shrink-0 text-(--color-danger)" aria-hidden="true" />
        <div>
            <p class="font-semibold">{{ __('shell.not_emergency') }}</p>
            @if ($building->manager_emergency_phone)
                <p>{{ __('shell.emergency_phone') }}: <a href="tel:{{ preg_replace('/[^0-9+]/', '', $building->manager_emergency_phone) }}" class="font-bold tnum">{{ $building->manager_emergency_phone }}</a></p>
            @else
                <p>{{ __('shell.emergency_phone_missing') }}</p>
            @endif
        </div>
    </div>

    <x-ui.privacy-note>{{ __('house.request.privacy') }}</x-ui.privacy-note>
</div>
