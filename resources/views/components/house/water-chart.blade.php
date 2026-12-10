@props(['bars', 'caption'])
{{-- Water-loss trend (WATER-001): server-rendered SVG bars (average loss charge per apartment, EUR) — no JS library,
     CSP-safe — with the same numbers as a table right below (the accessible equivalent, never colour alone). --}}
@php
    $n = count($bars);
    $step = 28;
    $width = max(320, 36 + $n * $step);
    $base = 132;
    $maxH = 104;
    $everyLabel = $n > 12 ? 3 : 1;
    $maxEur = $n > 0 ? max(array_column($bars, 'eur')) : 0;
@endphp
<figure class="stack" data-testid="water-chart">
    <div class="overflow-x-auto" style="color: var(--color-accent, #0e6169)">
        <svg viewBox="0 0 {{ $width }} 160" width="100%" height="180" role="img" aria-labelledby="water-chart-title" preserveAspectRatio="xMinYMid meet" class="min-w-[18rem]">
            <title id="water-chart-title">{{ $caption }}</title>
            <line x1="28" y1="{{ $base }}" x2="{{ $width - 4 }}" y2="{{ $base }}" stroke="currentColor" stroke-opacity=".35" stroke-width="1" />
            <text x="2" y="{{ $base - $maxH + 4 }}" font-size="10" fill="currentColor" fill-opacity=".8">{{ number_format($maxEur, 2, ',', '') }}</text>
            <text x="2" y="{{ $base }}" font-size="10" fill="currentColor" fill-opacity=".8">0</text>
            @foreach ($bars as $i => $bar)
                @php
                    $h = round($bar['height'] / 100 * $maxH, 1);
                    $x = 32 + $i * $step;
                @endphp
                <rect x="{{ $x }}" y="{{ $base - $h }}" width="18" height="{{ max(1, $h) }}" rx="3" fill="currentColor">
                    <title>{{ $bar['label'] }}: {{ number_format($bar['eur'], 2, ',', '') }} €</title>
                </rect>
                @if ($n <= 12)
                    <text x="{{ $x + 9 }}" y="{{ $base - $h - 4 }}" font-size="9" text-anchor="middle" fill="currentColor">{{ number_format($bar['eur'], 2, ',', '') }}</text>
                @endif
                @if ($i % $everyLabel === 0 || $i === $n - 1)
                    <text x="{{ $x + 9 }}" y="{{ $base + 16 }}" font-size="9" text-anchor="middle" fill="currentColor" fill-opacity=".8">{{ $bar['label'] }}</text>
                @endif
            @endforeach
        </svg>
    </div>
    <figcaption class="text-sm muted">{{ $caption }}</figcaption>
</figure>
