<x-filament-widgets::widget>
    <x-filament::section :heading="__('house.water.trend_title')">
        @if (count($bars) === 0)
            <p class="text-sm">{{ __('house.water.empty') }}</p>
        @else
            <x-house.water-chart :bars="$bars" :caption="__('house.water.chart_caption')" />
            <p class="mt-2 text-sm">{{ __('house.admin.water.summary', ['eur' => number_format($summary['avg_per_apartment'], 2, ',', ' '), 'months' => $summary['months']]) }}</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
