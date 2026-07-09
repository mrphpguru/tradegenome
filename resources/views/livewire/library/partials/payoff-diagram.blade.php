{{-- Options payoff diagram — profit/loss vs the underlying at expiry (the strategy's shape). Expects
     $diagram (PayoffDiagram), $strategy, $levelColor. --}}
<svg viewBox="0 0 {{ $diagram->width }} {{ $diagram->height }}" class="mt-3 w-full" role="img" aria-label="{{ $strategy->name }} payoff diagram">
    @if ($diagram->profitZone)
        <rect x="{{ $diagram->profitZone['x'] }}" y="{{ $diagram->profitZone['y'] }}" width="{{ $diagram->profitZone['width'] }}" height="{{ $diagram->profitZone['height'] }}" fill="#10b981" fill-opacity="0.10" />
    @endif
    <line x1="{{ $diagram->axisX1 }}" y1="{{ $diagram->zeroY }}" x2="{{ $diagram->axisX2 }}" y2="{{ $diagram->zeroY }}" stroke="#94a3b8" stroke-width="1" stroke-dasharray="4 3" />
    <text x="{{ $diagram->axisX2 - 2 }}" y="{{ $diagram->zeroY - 4 }}" font-size="9" text-anchor="end" fill="#94a3b8">P&amp;L = 0</text>
    <polyline points="{{ $diagram->line }}" fill="none" stroke="#334155" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
    @foreach ($diagram->labels as $lab)
        @php $lc = $levelColor[$lab['kind']] ?? '#64748b'; @endphp
        <text x="{{ $lab['x'] }}" y="{{ $lab['y'] }}" font-size="10.5" font-weight="600" text-anchor="{{ $lab['anchor'] }}" fill="{{ $lc }}">{{ $lab['text'] }}</text>
    @endforeach
</svg>
