{{-- Price action start (owner 24 Dec 2026, picture builder-trend-line.png approved): the Mark Library trend line in one sentence of
     pills, a picture of the chosen way, the rule read back in full, what each way means. Every setting is the trader's choice; the
     blocks and words come from contracts/strategy_vocabulary.json, the starting values from the library. Same card for every market. --}}
@php
    $def = $blocks['trend_line']['params'];
    $what = $ir['setup'][0]['params']['what'] ?? 'break';
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k, array $spec = []) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $spec + $def[$k], 'only' => null, 'tfWords' => $words];
    // the picture: closes of a made-up move, the line through its touches, the start candle
    [$closes, $touch, $mark, $said] = match ($what) {
        'retest' => [[46, 38, 30, 38, 50, 58, 50, 42, 52, 64, 72, 62, 54, 40, 34, 42, 51, 62, 51, 38, 28, 22], [2, 7, 12], 18, 'Sell: came back, held'],
        'bounce' => [[46, 38, 30, 38, 50, 58, 50, 42, 52, 64, 74, 66, 60, 54, 64, 74, 82, 88], [2, 7, 13], 14, 'Buy: held'],
        default => [[46, 38, 30, 38, 50, 58, 50, 42, 52, 64, 72, 62, 54, 62, 66, 48, 38, 30, 24], [2, 7, 12], 15, 'Sell: closed below'],
    };
    $n = count($closes);
    $x = fn (float $i) => 14 + $i * (332 / ($n - 1));
    $y = fn (float $p) => 150 - ($p - 15) * 1.65;
    $line = fn (float $i) => 27 + ($i - 2) * 2.4;
@endphp
<div class="tg-st-chips" role="group" aria-label="Price action">
    <button type="button" class="tg-st-pill" aria-pressed="true" wire:click="startKind('trend_line')">Trend line</button>
    @foreach (['Level', 'Structure', 'Zone', 'Candle'] as $soon)<button type="button" class="tg-st-pill" disabled aria-label="{{ $soon }}, coming soon">{{ $soon }}</button>@endforeach
    <span>coming soon</span>
</div>
<div class="tg-st-line">
    <span>When price</span>@include('livewire.admin.partials.builder-pill', $pill('what'))<span>a trend line on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))
    <span>candles, joining</span>@include('livewire.admin.partials.builder-pill', $pill('join'))<span>with at least</span>@include('livewire.admin.partials.builder-pill', $pill('touches'))<span>touches</span>
</div>
<div x-data="{ more: false }">
    <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
    <div class="tg-st-line" x-show="more" x-cloak>
        <span>Lines:</span>@include('livewire.admin.partials.builder-pill', $pill('slope'))
        @if ($what !== 'bounce')<span>· the break counts at</span>@include('livewire.admin.partials.builder-pill', $pill('confirm'))@endif
        <span>· a swing is the high or low of</span>@include('livewire.admin.partials.builder-pill', $pill('swing'))<span>candles on each side (smaller = more lines, bigger = fewer and longer)</span>
    </div>
</div>
<svg class="tg-tl-pic" viewBox="0 14 360 156" role="img" aria-label="{{ $said }}: {{ $def['what']['plain'][$what]['means'] }}">
    @foreach ($closes as $i => $c)
        @php $o = $i ? $closes[$i - 1] : $c + 6; $up = $c >= $o; $lo = in_array($i, $touch, true) ? $line($i) : min($o, $c) - 1.5; @endphp
        <g class="{{ $up ? 'up' : 'dn' }}"><path d="M{{ round($x($i), 1) }} {{ round($y(max($o, $c) + 2), 1) }}V{{ round($y($lo), 1) }}"/><rect x="{{ round($x($i) - 5, 1) }}" y="{{ round($y(max($o, $c)), 1) }}" width="10" height="{{ round(max(1.5, abs($o - $c) * 1.65), 1) }}"/></g>
    @endforeach
    <path class="line" d="M{{ round($x(0.5), 1) }} {{ round($y($line(0.5)), 1) }}L{{ round($x($n - 1), 1) }} {{ round($y($line($n - 1)), 1) }}"/>
    @foreach ($touch as $k => $i)<circle class="hit" cx="{{ round($x($i), 1) }}" cy="{{ round($y($line($i)), 1) }}" r="6"/><text x="{{ round($x($i), 1) }}" y="{{ round($y($line($i)) + 20, 1) }}" text-anchor="middle">{{ $k + 1 }}</text>@endforeach
    <circle class="now" cx="{{ round($x($mark), 1) }}" cy="{{ round($y($closes[$mark]), 1) }}" r="9"/>
    <text class="said" x="{{ $what === 'bounce' ? 346 : round($x($mark) - 14, 1) }}" y="{{ $what === 'bounce' ? 150 : round($y($closes[$mark]) + 46, 1) }}" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['what']['plain'] as $v => $c)<li @if ($v === $what) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
</ul>
