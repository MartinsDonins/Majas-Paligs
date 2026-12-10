<div class="stack-lg">
    <section class="stack">
        <h1 class="page-title">{{ __('house.water.title') }}</h1>
        <x-house.tabs :building="$building" active="water" />
        <p class="muted">{{ __('house.water.lead') }}</p>
    </section>

    <section class="card flex flex-wrap items-center justify-between gap-3" aria-labelledby="water-deadline-h">
        <div>
            <h2 id="water-deadline-h" class="text-base font-bold">{{ __('house.water.deadline_title') }}</h2>
            <p class="text-sm muted">{{ __('house.water.deadline_body') }}</p>
        </div>
        <span class="chip chip-warning shrink-0 tnum">{{ trans_choice('home.deadline.days', $daysToDeadline, ['count' => $daysToDeadline]) }}</span>
    </section>

    @if ($summary['months'] === 0)
        <x-ui.empty-state :title="__('house.water.empty')" />
    @else
        <section class="grid grid-cols-2 gap-3" aria-label="{{ __('house.water.summary_label') }}" data-testid="water-summary">
            <x-ui.stat-tile :value="number_format($summary['avg_per_apartment'], 2, ',', ' ').' €'" :label="__('house.water.avg_per_apartment')" />
            <x-ui.stat-tile :value="number_format($summary['total_eur'], 2, ',', ' ').' €'" :label="trans_choice('house.water.total_months', $summary['months'], ['count' => $summary['months']])" />
            @if ($summary['avg_percent'] !== null)
                <x-ui.stat-tile :value="number_format($summary['avg_percent'], 1, ',', ' ').' %'" :label="__('house.water.avg_percent')" />
            @endif
            <x-ui.stat-tile :value="number_format($summary['avg_loss_m3'], 1, ',', ' ').' m³'" :label="__('house.water.avg_loss_m3')" />
        </section>

        <section class="card stack" aria-labelledby="water-trend-h">
            <h2 id="water-trend-h" class="text-lg">{{ __('house.water.trend_title') }}</h2>
            <x-house.water-chart :bars="$bars" :caption="__('house.water.chart_caption')" />
            <details class="text-sm">
                <summary class="min-h-12 cursor-pointer py-2 font-semibold">{{ __('house.water.table_toggle') }}</summary>
                <div class="overflow-x-auto">
                    <table class="w-full text-left tnum" data-testid="water-table">
                        <thead>
                            <tr class="border-b border-(--color-line)">
                                <th scope="col" class="py-2 pr-3">{{ __('house.water.col.month') }}</th>
                                <th scope="col" class="py-2 pr-3">{{ __('house.water.col.house') }}</th>
                                <th scope="col" class="py-2 pr-3">{{ __('house.water.col.apartments') }}</th>
                                <th scope="col" class="py-2 pr-3">{{ __('house.water.col.loss') }}</th>
                                <th scope="col" class="py-2">{{ __('house.water.col.per_apartment') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows->reverse() as $m)
                                <tr class="border-b border-(--color-line)">
                                    <th scope="row" class="py-2 pr-3 font-semibold">{{ $m->period->format('m.Y') }}</th>
                                    <td class="py-2 pr-3">{{ number_format((float) $m->house_m3, 1, ',', ' ') }}</td>
                                    <td class="py-2 pr-3">{{ number_format((float) $m->apartments_m3, 1, ',', ' ') }}</td>
                                    <td class="py-2 pr-3">{{ number_format((float) $m->loss_m3, 1, ',', ' ') }}@if ($m->lossPercent() !== null) ({{ number_format($m->lossPercent(), 1, ',', '') }} %)@endif</td>
                                    <td class="py-2">{{ number_format($m->perApartmentEur(), 2, ',', ' ') }} €</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 muted">{{ __('house.water.units') }}</p>
            </details>
        </section>
    @endif

    <section class="card stack" aria-labelledby="water-options-h" data-testid="water-options">
        <h2 id="water-options-h" class="text-lg">{{ __('house.water.options_title') }}</h2>
        <p class="text-sm">{{ __('house.water.options_intro') }}</p>
        <ol class="stack">
            @foreach (['keep', 'remote', 'split', 'checks'] as $opt)
                <li class="rounded-(--radius-sm) border border-(--color-line) p-3">
                    <p class="font-bold">{{ __('house.water.option.'.$opt.'.title') }}</p>
                    <p class="text-sm">{{ __('house.water.option.'.$opt.'.body') }}</p>
                    <p class="mt-1 text-sm"><span class="font-semibold">{{ __('house.water.plus') }}</span> {{ __('house.water.option.'.$opt.'.plus') }}</p>
                    <p class="text-sm"><span class="font-semibold">{{ __('house.water.minus') }}</span> {{ __('house.water.option.'.$opt.'.minus') }}</p>
                </li>
            @endforeach
        </ol>
        <x-ui.banner variant="info" icon="scale">
            <p class="text-sm">{{ __('house.water.disclaimer') }}</p>
        </x-ui.banner>
    </section>

    <section class="card stack" aria-labelledby="water-calc-h" data-testid="water-calc">
        <h2 id="water-calc-h" class="flex items-center gap-2 text-lg"><x-lucide-calculator class="size-5 text-(--color-accent)" aria-hidden="true" /> {{ __('house.water.calc_title') }}</h2>
        <p class="text-sm muted">{{ __('house.water.calc_intro') }}</p>
        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field id="calc-cost" :label="__('house.water.calc_cost')">
                <input id="calc-cost" type="text" inputmode="decimal" wire:model.live.debounce.400ms="meterCost" class="input tnum" autocomplete="off">
            </x-ui.field>
            <x-ui.field id="calc-fee" :label="__('house.water.calc_fee')">
                <input id="calc-fee" type="text" inputmode="decimal" wire:model.live.debounce.400ms="yearlyFee" class="input tnum" autocomplete="off">
            </x-ui.field>
            <x-ui.field id="calc-reduction" :label="__('house.water.calc_reduction')">
                <input id="calc-reduction" type="number" inputmode="numeric" min="0" max="100" wire:model.live.debounce.400ms="reduction" class="input tnum">
            </x-ui.field>
        </div>
        <div class="banner" role="status" aria-live="polite" data-testid="water-calc-result">
            <x-lucide-info class="mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <div class="text-sm">
                @if ($summary['months'] === 0)
                    <p>{{ __('house.water.calc_no_data') }}</p>
                @elseif ($payback === null)
                    <p>{{ __('house.water.calc_enter') }}</p>
                @else
                    <p>{{ __('house.water.calc_saving', ['eur' => number_format($payback['saving_month'], 2, ',', ' '), 'pct' => $reductionValue, 'avg' => number_format($summary['avg_per_apartment'], 2, ',', ' ')]) }}</p>
                    @if ($payback['months'] === null)
                        <p class="font-semibold">{{ __('house.water.calc_never') }}</p>
                    @else
                        <p class="font-semibold">{{ trans_choice('house.water.calc_months', $payback['months'], ['count' => $payback['months'], 'years' => number_format($payback['months'] / 12, 1, ',', '')]) }}</p>
                    @endif
                @endif
                <p class="muted">{{ __('house.water.calc_note') }}</p>
            </div>
        </div>
    </section>

    <x-ui.privacy-note>{{ __('house.water.privacy') }}</x-ui.privacy-note>
</div>
