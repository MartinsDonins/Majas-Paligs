<x-filament-panels::page>
    @php($cars = $this->cars())
    @php($permits = $this->permits())
    @php($frequent = collect($cars)->where('frequent', true)->count())

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-filament::section>
            <p class="text-3xl font-bold tabular-nums" data-testid="guests-cars">{{ count($cars) }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('parking.guests.tile_cars') }}</p>
        </x-filament::section>
        <x-filament::section>
            <p class="text-3xl font-bold tabular-nums {{ $frequent > 0 ? 'text-warning-600 dark:text-warning-400' : '' }}" data-testid="guests-frequent">{{ $frequent }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('parking.guests.tile_frequent', ['days' => $this->frequentDays()]) }}</p>
        </x-filament::section>
        <x-filament::section>
            <p class="text-3xl font-bold tabular-nums">{{ count($permits) }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('parking.guests.tile_permits') }}</p>
        </x-filament::section>
        <x-filament::section>
            <p class="text-3xl font-bold tabular-nums">{{ collect($cars)->sum('residents') }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('parking.guests.tile_residents') }}</p>
        </x-filament::section>
    </div>

    <x-filament::section :heading="__('parking.guests.cars_title')" :description="__('parking.guests.cars_lead', ['days' => $this->frequentDays()])" icon="heroicon-o-truck">
        @if ($cars === [])
            <p class="text-sm text-gray-500" data-testid="guests-empty">{{ __('parking.guests.empty') }}</p>
        @else
            {{-- The table scrolls inside its own box on a phone; the page itself never scrolls sideways. --}}
            <div class="-mx-2 overflow-x-auto">
                <table class="w-full min-w-[40rem] text-start text-sm" data-testid="guests-cars-table">
                    <thead>
                        <tr class="border-b border-gray-200 text-start text-xs uppercase tracking-wide text-gray-500 dark:border-white/10">
                            <th class="px-2 py-2 text-start">{{ __('parking.guests.col_car') }}</th>
                            <th class="px-2 py-2 text-end">{{ __('parking.guests.col_days_30') }}</th>
                            <th class="px-2 py-2 text-end">{{ __('parking.guests.col_days_90') }}</th>
                            <th class="px-2 py-2 text-end">{{ __('parking.guests.col_permits') }}</th>
                            <th class="px-2 py-2 text-start">{{ __('parking.guests.col_last') }}</th>
                            <th class="px-2 py-2 text-start">{{ __('parking.guests.col_flags') }}</th>
                            <th class="px-2 py-2"><span class="sr-only">{{ __('parking.guests.reveal') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cars as $car)
                            <tr class="border-b border-gray-100 dark:border-white/5" data-ref="{{ $car['ref'] }}" @if ($car['frequent']) data-frequent @endif>
                                <td class="px-2 py-3 font-mono font-semibold">{{ $car['ref'] }}</td>
                                <td class="px-2 py-3 text-end text-base font-bold tabular-nums">{{ $car['days_30'] }}</td>
                                <td class="px-2 py-3 text-end tabular-nums">{{ $car['days_90'] }}</td>
                                <td class="px-2 py-3 text-end tabular-nums">{{ $car['permits'] }}</td>
                                <td class="px-2 py-3 tabular-nums">{{ \Carbon\CarbonImmutable::parse($car['last_seen'])->format('d.m.Y') }}</td>
                                <td class="px-2 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        @if ($car['frequent'])
                                            <x-filament::badge color="warning" icon="heroicon-o-flag">{{ __('parking.guests.flag_frequent') }}</x-filament::badge>
                                        @endif
                                        @if ($car['registered'])
                                            <x-filament::badge color="info" icon="heroicon-o-home">{{ __('parking.guests.flag_registered') }}</x-filament::badge>
                                        @endif
                                        @if ($car['residents'] > 0)
                                            <x-filament::badge color="gray" icon="heroicon-o-users">{{ __('parking.guests.flag_residents', ['n' => $car['residents']]) }}</x-filament::badge>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-2 py-3 text-end">{{ ($this->revealAction)(['ref' => $car['ref']]) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('parking.guests.permits_title')" :description="__('parking.guests.permits_lead')" icon="heroicon-o-ticket" collapsible>
        @if ($permits === [])
            <p class="text-sm text-gray-500">{{ __('parking.guests.empty') }}</p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/5" data-testid="guests-permits">
                @foreach ($permits as $p)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" data-permit="{{ $p['number'] }}">
                        <div class="min-w-0">
                            <p class="font-mono font-semibold">{{ $p['number'] }}</p>
                            <p class="text-xs text-gray-500">{{ __('parking.permit_state.'.$p['status']) }} · {{ trans_choice('parking.guests.days', $p['days'], ['count' => $p['days']]) }} · {{ \Carbon\CarbonImmutable::parse($p['last_seen'])->format('d.m.Y') }}</p>
                        </div>
                        <div class="flex flex-wrap gap-1">
                            @foreach ($p['cars'] as $ref)
                                <x-filament::badge :color="count($p['cars']) === 1 ? 'warning' : 'gray'" class="font-mono">{{ $ref }}</x-filament::badge>
                            @endforeach
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <p class="flex items-start gap-2 text-sm text-gray-500 dark:text-gray-400">
        <x-filament::icon icon="heroicon-o-lock-closed" class="mt-0.5 size-4 shrink-0" /> {{ __('parking.guests.privacy') }}
    </p>
</x-filament-panels::page>
