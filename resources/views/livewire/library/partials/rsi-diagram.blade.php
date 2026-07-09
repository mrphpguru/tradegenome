{{-- RSI / oscillator diagram — a 0–100 sub-panel with the indicator curve + overbought/oversold bands.
     Expects $diagram (OscillatorDiagram), $strategy, $levelColor. --}}
<svg viewBox="0 0 {{ $diagram->width }} {{ $diagram->height }}" class="mt-3 w-full" role="img" aria-label="{{ $strategy->name }} RSI diagram">
    @foreach ($diagram->gridlines as $g)
        <line x1="{{ $g['x1'] }}" y1="{{ $g['y'] }}" x2="{{ $g['x2'] }}" y2="{{ $g['y'] }}" stroke="#e2e8f0" stroke-width="1" />
    @endforeach
    @foreach ($diagram->bands as $b)
        @php $bc = $levelColor[$b['kind']] ?? '#94a3b8'; @endphp
        <line x1="{{ $b['x1'] }}" y1="{{ $b['y'] }}" x2="{{ $b['x2'] }}" y2="{{ $b['y'] }}" stroke="{{ $bc }}" stroke-width="1" stroke-dasharray="4 3" />
        <text x="{{ $b['labelX'] }}" y="{{ $b['y'] + 3.5 }}" font-size="11" fill="{{ $bc }}">{{ $b['text'] }}</text>
    @endforeach
    <polyline points="{{ $diagram->line }}" fill="none" stroke="#8b5cf6" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round" />
</svg>
