{{-- Price action › Zone (owner 24 Dec 2026, pictures trend-lines/zones approved): one sentence of pills, a picture of the chosen zone and
     what price does at it, the rule read back in full, what each zone means. Needs builder-price's variables. --}}
@php
    $def = $blocks['zone']['params'];
    $p = $ir['setup'][0]['params'];
    $what = $p['what'] ?? $def['what']['default'];
    $zone = $p['zone'] ?? $def['zone']['default'];
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $def[$k], 'only' => null, 'tfWords' => $words];
    // the picture: closes of a made-up move that made the zone, then what price does at it; the zone lies over the market, except for
    // a bounce, a retest and a channel's bounce, drawn at a low
    $low = $what === 'bounce' && $zone !== 'equal_hl';
    if ($zone === 'channel') {
        $slope = 1.95;
        $at = fn (int $i, bool $top) => 28 + $slope * $i + ($top ? 32 : 0);
        $made = [38, 50, 60, 52, 40, 52, 64, 72, 64, 56, 50, 62, 74, 83, 76, 68];
        $end = match ($what) {
            'bounce' => [66, 63, 76, 86, 94],
            'retest' => [84, 94, 106, 114, 106, 102, 114, 124],
            'sweep' => [84, 93, 90, 80, 72],
            default => [84, 94, 106, 114, 122],
        };
        $touch = [[2, true], [4, false], [7, true], [10, false], [13, true]];
    } else {
        $band = $zone === 'equal_hl' ? [79, 81] : [77, 85];
        $at = fn (int $i, bool $top) => $band[$top ? 1 : 0];
        $made = [40, 52, 66, 76, 68, 58, 50, 46, 56, 68, 76, 70, 62, 56, 64, 76];
        $end = match ($what) {
            'bounce' => [66, 60, 74, 64, 54, 46],
            'retest' => [70, 78, 94, 104, 96, 88, 98, 110],
            'sweep' => [68, 75, 74, 62, 52, 44],
            default => [70, 78, 94, 104, 112],
        };
        $touch = [[3, true], [10, true], ...($zone === 'equal_hl' ? [] : [[15, true]])];
        if ($low) {  // the same move upside down: a support zone
            [$made, $end, $band] = [array_map(fn ($v) => 130 - $v, $made), array_map(fn ($v) => 130 - $v, $end), [130 - $band[1], 130 - $band[0]]];
            $at = fn (int $i, bool $top) => $band[$top ? 1 : 0];
            $touch = array_map(fn ($t) => [$t[0], false], $touch);
        }
    }
    $closes = [...$made, ...$end];
    $n = count($closes);
    $mark = 16 + ['bounce' => $zone === 'channel' ? 2 : 3, 'retest' => 6, 'sweep' => 2, 'break' => 2][$what];
    $said = $low ? 'Buy: turned away' : ['bounce' => 'Sell: turned away', 'retest' => 'Buy: came back, held', 'sweep' => 'Sell: closed back below', 'break' => 'Buy: closed above'][$what];
    [$min, $max] = [min($closes) - ($low ? 16 : 6), max($closes) + 6];
    $x = fn (float $i) => round(14 + $i * (332 / ($n - 1)), 1);
    $y = fn (float $v) => round(152 - ($v - $min) * (128 / ($max - $min)), 1);
@endphp
<div class="tg-st-line">
    <span>When price</span>@include('livewire.admin.partials.builder-pill', $pill('what'))@if ($zone !== 'equal_hl')<span>a</span>@endif@include('livewire.admin.partials.builder-pill', $pill('zone'))<span>on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))<span>candles</span>
</div>
<div x-data="{ more: false }">
    <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
    @if ($zone === 'sr_zone')<div class="tg-st-line" x-show="more" x-cloak><span>A zone needs at least</span>@include('livewire.admin.partials.builder-pill', $pill('touches'))<span>touches, no more than</span>@include('livewire.admin.partials.builder-pill', $pill('height_atr'))<span>ATR apart (1 ATR = a usual candle's range)</span></div>@endif
    <div class="tg-st-line" x-show="more" x-cloak><span>A swing is the high or low of</span>@include('livewire.admin.partials.builder-pill', $pill('swing'))<span>candles on each side (smaller = more zones, bigger = fewer)</span></div>
</div>
<svg class="tg-tl-pic" viewBox="0 8 360 164" role="img" aria-label="{{ $said }}: {{ $def['zone']['plain'][$zone]['means'] }}">
    @if ($zone === 'channel')
        <path class="line" d="M{{ $x(0) }} {{ $y($at(0, true)) }}L{{ $x($n - 1) }} {{ $y($at($n - 1, true)) }}M{{ $x(0) }} {{ $y($at(0, false)) }}L{{ $x($n - 1) }} {{ $y($at($n - 1, false)) }}"/>
    @else
        <rect class="band" x="{{ $x($touch[0][0]) }}" y="{{ $y($at(0, true)) }}" width="{{ round(352 - $x($touch[0][0]), 1) }}" height="{{ round($y($at(0, false)) - $y($at(0, true)), 1) }}"/>
    @endif
    @foreach ($closes as $i => $c)
        @php
            $o = $i ? $closes[$i - 1] : $c + ($low ? 5 : -5);
            [$h, $l] = [max($o, $c) + 1.5, min($o, $c) - 1.5];
            foreach ($touch as [$k, $top]) {
                if ($k === $i) {
                    [$h, $l] = $top ? [$zone === 'channel' ? $at($i, true) : 80, $l] : [$h, $zone === 'channel' ? $at($i, false) : 50];
                }
            }
            if ($i === $mark && $what === 'bounce') {
                [$h, $l] = $low ? [$h, $zone === 'channel' ? $at($i, false) : 50] : [80, $l];
            }
            if ($i === $mark && $what === 'sweep') {
                $h = $at($i, true) + 9;
            }
        @endphp
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i) }} {{ $y($h) }}V{{ $y($l) }}"/><rect x="{{ $x($i) - 4.5 }}" y="{{ $y(max($o, $c)) }}" width="9" height="{{ round(max(1.5, $y(min($o, $c)) - $y(max($o, $c))), 1) }}"/></g>
    @endforeach
    @foreach ($touch as [$k, $top])<circle class="touch" cx="{{ $x($k) }}" cy="{{ $y($zone === 'channel' ? $at($k, $top) : ($top ? 80 : 50)) }}" r="4"/>@endforeach
    <circle class="now" cx="{{ $x($mark) }}" cy="{{ $y($closes[$mark]) }}" r="9"/>
    <text class="said" x="350" y="168" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['zone']['plain'] as $v => $c)<li @if ($v === $zone) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
    <li class="on"><b>{{ $def['what']['plain'][$what]['label'] }}</b>: {{ $def['what']['plain'][$what]['means'] }}</li>
</ul>
