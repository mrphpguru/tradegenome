{{-- Price action › Zone (owner 24 Dec 2026, pictures trend-lines/zones approved): one sentence of pills, a picture of the chosen zone and
     what price does at it, the rule read back in full, what each zone means. Needs builder-price's variables. --}}
@php
    $def = $blocks['zone']['params'];
    $p = $ir['setup'][0]['params'];
    $what = $p['what'] ?? $def['what']['default'];
    $zone = $p['zone'] ?? $def['zone']['default'];
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $def[$k], 'only' => null, 'tfWords' => $words];
    $move = in_array($zone, ['order_block', 'supply_demand', 'fib', 'fvg'], true);  // zones a strong move left behind: the box marks the candles that made them
    // the picture: closes of a made-up move that made the zone, then what price does at it; the zone lies over the market, except for
    // a bounce, a retest and a channel's bounce, drawn at a low
    $low = $move ? $what !== 'break' && $what !== 'retest' : $what === 'bounce' && $zone !== 'equal_hl';
    if ($move) {  // drawn as a demand zone under the market; turned over for the two ways that go up through a supply zone
        [$from, $to, $band] = ['order_block' => [5, 5, [42, 52]], 'supply_demand' => [4, 7, [43, 55]], 'fib' => [12, 12, [44, 53]], 'fvg' => [5, 7, [48, 58]]][$zone];
        $made = match ($zone) {
            'order_block', 'fvg' => [74, 68, 62, 56, 50, 44, 60, 76, 88, 84, 94, 102, 96, 88, 80, 72],
            'supply_demand' => [84, 76, 66, 56, 48, 51, 47, 50, 66, 84, 98, 94, 102, 92, 82, 72],
            default => [30, 22, 14, 24, 36, 32, 46, 58, 54, 66, 78, 74, 90, 84, 78, 71],
        };
        $end = match ($what) {
            'bounce' => [64, 57, 66, 78, 90],
            'retest' => [62, 50, 34, 24, 32, 40, 28, 18],
            'sweep' => [62, 56, 60, 72, 84],
            default => [62, 50, 34, 24, 16],
        };
        $broken = 79;
        if (! $low) {
            [$made, $end, $band, $broken] = [array_map(fn ($v) => 130 - $v, $made), array_map(fn ($v) => 130 - $v, $end), [130 - $band[1], 130 - $band[0]], 130 - $broken];
        }
        $at = fn (int $i, bool $top) => $band[$top ? 1 : 0];
        $touch = [];
    } elseif ($zone === 'channel') {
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
    $mark = 16 + ['bounce' => $zone === 'channel' || $move ? 2 : 3, 'retest' => 6, 'sweep' => 2, 'break' => 2][$what];
    $said = $low ? ($what === 'sweep' ? 'Buy: closed back above' : 'Buy: turned away') : ['bounce' => 'Sell: turned away', 'retest' => 'Buy: came back, held', 'sweep' => 'Sell: closed back below', 'break' => 'Buy: closed above'][$what];
    [$min, $max] = [min($closes) - ($low ? 16 : 6), max($closes) + 6];
    $left = $move ? $from - 0.5 : $touch[0][0];
    $x = fn (float $i) => round(14 + $i * (332 / ($n - 1)), 1);
    $y = fn (float $v) => round(152 - ($v - $min) * (128 / ($max - $min)), 1);
@endphp
<div class="tg-st-line">
    <span>When price</span>@include('livewire.admin.partials.builder-pill', $pill('what'))@if ($zone !== 'equal_hl')<span>{{ $zone === 'order_block' ? 'an' : 'a' }}</span>@endif@include('livewire.admin.partials.builder-pill', $pill('zone'))<span>on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))<span>candles</span>
</div>
@if ($zone === 'fib')
    <div class="tg-st-line"><span>The pullback gives back</span>@include('livewire.admin.partials.builder-pill', $pill('part'))<span>of the last move</span></div>
@endif
<div x-data="{ more: false }">
    <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
    @if ($zone === 'sr_zone')<div class="tg-st-line" x-show="more" x-cloak><span>A zone needs at least</span>@include('livewire.admin.partials.builder-pill', $pill('touches'))<span>touches, no more than</span>@include('livewire.admin.partials.builder-pill', $pill('height_atr'))<span>ATR apart (1 ATR = a usual candle's range)</span></div>@endif
    @if ($zone === 'supply_demand')
        <div class="tg-st-line" x-show="more" x-cloak><span>The strong move must close at least</span>@include('livewire.admin.partials.builder-pill', $pill('move_atr'))<span>ATR away within 3 candles (1 ATR = a usual candle's range)</span></div>
    @else
    <div class="tg-st-line" x-show="more" x-cloak><span>A swing is the high or low of</span>@include('livewire.admin.partials.builder-pill', $pill('swing'))<span>candles on each side (smaller = more zones, bigger = fewer)</span></div>
    @endif
</div>
@include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-params-', 'skip' => 'f-ir-setup-0-params-items'])
<svg class="tg-tl-pic" viewBox="0 8 360 164" role="img" aria-label="{{ $said }}: {{ $def['zone']['plain'][$zone]['means'] }}">
    @if ($zone === 'channel')
        <path class="line" d="M{{ $x(0) }} {{ $y($at(0, true)) }}L{{ $x($n - 1) }} {{ $y($at($n - 1, true)) }}M{{ $x(0) }} {{ $y($at(0, false)) }}L{{ $x($n - 1) }} {{ $y($at($n - 1, false)) }}"/>
    @else
        <rect class="band" x="{{ $x($left) }}" y="{{ $y($at(0, true)) }}" width="{{ round(352 - $x($left), 1) }}" height="{{ round($y($at(0, false)) - $y($at(0, true)), 1) }}"/>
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
            if ($move) {  // one tail into the zone, or past it
                $l = match (true) {
                    $what === 'bounce' && $i === $mark - 1, $what === 'retest' && $i === $mark => $band[1] - 5,
                    $what === 'sweep' && $i === $mark => $band[0] - 8,
                    default => $l,
                };
            } elseif ($i === $mark && $what === 'bounce') {
                [$h, $l] = $low ? [$h, $zone === 'channel' ? $at($i, false) : 50] : [80, $l];
            }
            if (! $move && $i === $mark && $what === 'sweep') {
                $h = $at($i, true) + 9;
            }
        @endphp
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i) }} {{ $y($h) }}V{{ $y($l) }}"/><rect x="{{ $x($i) - 4.5 }}" y="{{ $y(max($o, $c)) }}" width="9" height="{{ round(max(1.5, $y(min($o, $c)) - $y(max($o, $c))), 1) }}"/></g>
    @endforeach
    @foreach ($touch as [$k, $top])<circle class="touch" cx="{{ $x($k) }}" cy="{{ $y($zone === 'channel' ? $at($k, $top) : ($top ? 80 : 50)) }}" r="4"/>@endforeach
    @if ($move)
        @if ($zone === 'order_block')<path class="line" stroke-dasharray="4 3" d="M{{ $x(0) }} {{ $y($broken) }}H{{ $x(8.5) }}"/>@endif
        @if ($zone === 'fib')
            @php $move = $low ? [12, 92] : [118, 38]; $edge = explode(' to ', $def['part']['words'][$p['part'] ?? $def['part']['default']]); @endphp
            <path class="made" d="M{{ $x(2) }} {{ $y($move[0]) }}L{{ $x(12) }} {{ $y($move[1]) }}"/><circle class="made" cx="{{ $x(2) }}" cy="{{ $y($move[0]) }}" r="4"/><circle class="made" cx="{{ $x(12) }}" cy="{{ $y($move[1]) }}" r="4"/>
            <text class="swing" x="{{ $x(11.3) }}" y="{{ $y($band[$low ? 1 : 0]) + 3 }}" text-anchor="end">{{ $edge[0] }}%</text><text class="swing" x="{{ $x(11.3) }}" y="{{ $y($band[$low ? 0 : 1]) + 3 }}" text-anchor="end">{{ $edge[1] }}</text>
        @else
        <rect class="made" x="{{ $x($from - 0.5) }}" y="{{ $y($band[1]) - 2 }}" width="{{ round($x($to + 0.5) - $x($from - 0.5), 1) }}" height="{{ round($y($band[0]) - $y($band[1]) + 4, 1) }}"/>
        @endif
    @endif
    <circle class="now" cx="{{ $x($mark) }}" cy="{{ $y($closes[$mark]) }}" r="9"/>
    <text class="said" x="350" y="168" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['zone']['plain'] as $v => $c)<li @if ($v === $zone) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
    <li class="on"><b>{{ $def['what']['plain'][$what]['label'] }}</b>: {{ $def['what']['plain'][$what]['means'] }}</li>
</ul>
@foreach ($startNotes as $note)<p class="tg-st-help" data-note>{{ $note }}</p>@endforeach
