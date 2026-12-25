{{-- Price action › Structure (owner 24 Dec 2026, pictures trend-lines/structure approved): one sentence of pills, a picture of the
     chosen way, the rule read back in full, what each way means. Needs builder-price's variables. --}}
@php
    $def = $blocks['structure']['params'];
    $what = $ir['setup'][0]['params']['what'] ?? $def['what']['default'];
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $def[$k], 'only' => null, 'tfWords' => $words];
    // the picture: one up trend, then what each way waits for; [closes after it, start candle, broken swing, its price, words]
    $up = [30, 24, 34, 44, 54, 48, 42, 38, 50, 62, 72, 66, 60, 56];
    $swings = [[4, 'High', true], [7, 'Low', false], [10, 'Higher high', true], [13, 'Higher low', false]];
    [$then, $mark, $ref, $level, $said] = match ($what) {
        'continue_back' => [[66, 82, 90, 84, 76, 86, 94], 19, 10, 73.5, 'Buy: came back, held'],
        'turn' => [[64, 60, 50, 42, 34], 16, 13, 54.5, 'Sell: closed below the last low'],
        'turn_back' => [[64, 58, 46, 38, 46, 52, 42, 32], 20, 13, 54.5, 'Sell: came back, turned away'],
        default => [[66, 80, 88, 96], 15, 10, 73.5, 'Buy: closed above the last high'],
    };
    $closes = [...$up, ...$then];
    $n = count($closes);
    $x = fn (int $i) => round(14 + $i * (332 / ($n - 1)), 1);
    $y = fn (float $p) => round(158 - ($p - 20) * 1.5, 1);
@endphp
<div class="tg-st-line">
    <span>When the market</span>@include('livewire.admin.partials.builder-pill', $pill('what'))<span>on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))<span>candles</span>
</div>
<div x-data="{ more: false }">
    <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
    <div class="tg-st-line" x-show="more" x-cloak>
        <span>A swing is the high or low of</span>@include('livewire.admin.partials.builder-pill', $pill('swing'))<span>candles on each side (smaller = more highs and lows, bigger = fewer; the chart's BOS / CHoCH labels use 2)</span>
    </div>
</div>
@include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-params-', 'skip' => 'f-ir-setup-0-params-items'])
<svg class="tg-tl-pic" viewBox="0 14 360 156" role="img" aria-label="{{ $said }}: {{ $def['what']['plain'][$what]['means'] }}">
    @foreach ($closes as $i => $c)
        @php $o = $i ? $closes[$i - 1] : $c + 5; @endphp
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i) }} {{ $y(max($o, $c) + 1.5) }}V{{ $y(min($o, $c) - 1.5) }}"/><rect x="{{ $x($i) - 5 }}" y="{{ $y(max($o, $c)) }}" width="10" height="{{ round(max(1.5, abs($o - $c) * 1.5), 1) }}"/></g>
    @endforeach
    @foreach ($swings as [$i, $name, $top])<text class="swing" x="{{ $x($i) }}" y="{{ $y($closes[$i]) + ($top ? -7 : 14) }}" text-anchor="middle">{{ $name }}</text>@endforeach
    <path class="line" d="M{{ $x($ref) }} {{ $y($level) }}H352"/>
    <circle class="now" cx="{{ $x($mark) }}" cy="{{ $y($closes[$mark]) }}" r="9"/>
    <text class="said" x="350" y="{{ str_starts_with($said, 'Buy') ? 162 : 34 }}" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['what']['plain'] as $v => $c)<li @if ($v === $what) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
</ul>
@foreach ($startNotes as $note)<p class="tg-st-help" data-note>{{ $note }}</p>@endforeach
