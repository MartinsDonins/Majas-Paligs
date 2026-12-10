{{-- "Pārbaudīt sarakstu" (PARK-023): four lists, permit / apartment numbers and vehicle aliases only — never a plate. --}}
<x-filament-panels::page>
    @php($lists = $this->lists())

    <x-filament::section icon="heroicon-o-information-circle">
        <p class="text-sm">{{ __('neighbours.admin.check.intro') }}</p>
        @if ($url = $this->exportUrl())
            <p class="mt-2 text-sm"><a href="{{ $url }}" class="text-primary-600 underline" data-testid="permit-check-export">{{ __('neighbours.admin.check.export') }}</a></p>
        @endif
    </x-filament::section>

    @foreach (['without_car', 'shared_car', 'expired_bound', 'over_count'] as $key)
        <x-filament::section :heading="__('neighbours.admin.check.'.$key).' ('.count($lists[$key]).')'" data-testid="permit-check-{{ $key }}">
            @if ($lists[$key] === [])
                <p class="text-sm text-gray-500"><x-filament::icon icon="heroicon-o-check-circle" class="inline h-4 w-4 text-success-600" /> {{ __('neighbours.admin.check.none') }}</p>
            @else
                <ul class="divide-y divide-gray-100 text-sm dark:divide-white/10">
                    @foreach ($lists[$key] as $row)
                        <li class="py-2">
                            @switch($key)
                                @case('without_car')
                                    {{ __('neighbours.admin.check.row_permit', ['number' => $row['number'], 'apartment' => $row['apartment']]) }}
                                    @break
                                @case('shared_car')
                                    {{ __('neighbours.admin.check.row_shared', ['vehicle' => $row['vehicle'], 'permits' => implode(', ', $row['permits']), 'apartment' => $row['apartment']]) }}
                                    @break
                                @case('expired_bound')
                                    {{ __('neighbours.admin.check.row_expired', ['number' => $row['number'], 'apartment' => $row['apartment'], 'date' => $row['valid_to']]) }}
                                    @break
                                @default
                                    {{ __('neighbours.admin.check.row_over', ['apartment' => $row['apartment'], 'count' => $row['count'], 'allowed' => $row['allowed']]) }}
                            @endswitch
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
