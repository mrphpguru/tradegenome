{{-- Price diagram — candles + indicator line-series + horizontal levels. Expects $diagram, $strategy, $levelColor. --}}
@php $lineColor = ['fast' => '#0ea5e9', 'slow' => '#f59e0b', 'trend' => '#8b5cf6']; @endphp
<svg viewBox="0 0 {{ $diagram->width }} {{ $diagram->height }}" class="mt-3 w-full" role="img" aria-label="{{ $strategy->name }} setup diagram">
    @foreach ($diagram->levels as $lvl)
        @php $col = $levelColor[$lvl['kind']] ?? '#94a3b8'; @endphp
        <line x1="{{ $lvl['x1'] }}" y1="{{ $lvl['y'] }}" x2="{{ $lvl['x2'] }}" y2="{{ $lvl['y'] }}" stroke="{{ $col }}" stroke-width="1" stroke-dasharray="4 3" />
        <text x="{{ $lvl['labelX'] }}" y="{{ $lvl['y'] + 3.5 }}" font-size="11" fill="{{ $col }}">{{ $lvl['text'] }}</text>
    @endforeach
    @foreach ($diagram->lines as $line)
        @php $lc = $lineColor[$line['color']] ?? $line['color'] ?? '#8b5cf6'; @endphp
        <polyline points="{{ $line['points'] }}" fill="none" stroke="{{ $lc }}" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round" />
        @if ($line['name'])
            <text x="{{ $line['labelX'] }}" y="{{ $line['labelY'] }}" font-size="11" font-weight="600" fill="{{ $lc }}">{{ $line['name'] }}</text>
        @endif
    @endforeach
    @foreach ($diagram->candles as $c)
        @php $col = $c['up'] ? '#10b981' : '#f43f5e'; @endphp
        <line x1="{{ $c['wickX'] }}" y1="{{ $c['wickTop'] }}" x2="{{ $c['wickX'] }}" y2="{{ $c['wickBottom'] }}" stroke="{{ $col }}" stroke-width="1.25" />
        <rect x="{{ $c['bodyLeft'] }}" y="{{ $c['bodyTop'] }}" width="{{ $c['bodyWidth'] }}" height="{{ $c['bodyHeight'] }}" rx="1" fill="{{ $col }}" />
        @if ($c['label'])
            <text x="{{ $c['labelX'] }}" y="{{ $diagram->labelBaseline }}" font-size="10.5" text-anchor="middle" fill="#64748b">{{ $c['label'] }}</text>
        @endif
    @endforeach
</svg>
