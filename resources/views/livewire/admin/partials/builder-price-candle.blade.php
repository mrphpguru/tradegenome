{{-- Price action › Candle (owner 24 Dec 2026, pictures trend-lines/candles approved): one sentence of pills, the levels when it must
     stand at one, a picture of the chosen shape, the rule read back in full, what each shape means. Needs builder-price's variables. --}}
@php
    $def = $blocks['candle_shape']['params'];
    $p = $ir['setup'][0]['params'];
    $what = $p['what'] ?? $def['what']['default'];
    $where = $p['where'] ?? $def['where']['default'];
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $def[$k], 'only' => null, 'tfWords' => $words];
    // the picture: a made-up fall to an earlier low, then the shape; [open, close, high, low]; the box = its first and last candle
    $fall = [[92, 84], [84, 87], [87, 76], [76, 79], [79, 68], [68, 58], [58, 46], [46, 52], [52, 62], [62, 70], [70, 66], [66, 56]];
    [$end, $from, $mark, $said] = match ($what) {
        'rejection' => [[[56, 49], [50, 54, 56, 32], [54, 64], [64, 72], [72, 69], [69, 80]], 13, 13, 'Buy: long tail down'],
        'strong' => [[[56, 50], [50, 48, 53, 42], [48, 68, 69, 46], [68, 72], [72, 70], [70, 82]], 14, 14, 'Buy: strong green candle'],
        'inside_break' => [[[56, 38, 60, 34], [41, 46, 50, 39], [46, 43, 51, 38], [43, 66, 68, 42], [66, 71], [71, 69], [69, 80]], 12, 15, 'Buy: closed past the big candle'],
        default => [[[56, 47, 60, 42], [46, 62, 64, 41], [62, 68], [68, 76], [76, 73], [73, 84]], 12, 13, 'Buy: green covers red'],
    };
    $candles = array_map(fn ($c) => [$c[0], $c[1], $c[2] ?? max($c[0], $c[1]) + 2, $c[3] ?? min($c[0], $c[1]) - 2], [...$fall, ...$end]);
    $n = count($candles);
    $x = fn (int $i) => round(14 + $i * (332 / ($n - 1)), 1);
    $y = fn (float $v) => round(158 - ($v - 28) * 1.75, 1);
    $shape = array_slice($candles, $from, $mark - $from + 1);
    [$top, $bottom] = [$y(max(array_column($shape, 2))) - 5, $y(min(array_column($shape, 3))) + 5];
@endphp
<div class="tg-st-line">
    <span>When {{ str_starts_with($def['what']['words'][$what], 'an ') ? 'an' : 'a' }}</span>@include('livewire.admin.partials.builder-pill', $pill('what'))<span>closes on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))<span>candles</span>@include('livewire.admin.partials.builder-pill', $pill('where'))
</div>
@if ($where === 'level')@include('livewire.admin.partials.builder-levels')@endif
<div x-data="{ more: false }">
    <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
    <div class="tg-st-line" x-show="more" x-cloak><span>Smallest height of the shape, high to low</span>@include('livewire.admin.partials.builder-pill', $pill('min_atr'))<span>(0 = any size; 1 ATR = a usual candle's range)</span></div>
    @if ($where === 'swing')<div class="tg-st-line" x-show="more" x-cloak><span>The last high or low is a swing of</span>@include('livewire.admin.partials.builder-pill', $pill('swing'))<span>candles on each side</span></div>@endif
</div>
@include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-params-', 'skip' => 'f-ir-setup-0-params-items'])
<svg class="tg-tl-pic" viewBox="0 14 360 156" role="img" aria-label="{{ $said }}: {{ $def['what']['plain'][$what]['means'] }}">
    <rect class="shape" x="{{ $x($from) - 10 }}" y="{{ $top }}" width="{{ round($x($mark) - $x($from) + 20, 1) }}" height="{{ round($bottom - $top, 1) }}" rx="4"/>
    @foreach ($candles as $i => [$o, $c, $h, $l])
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i) }} {{ $y($h) }}V{{ $y($l) }}"/><rect x="{{ $x($i) - 5 }}" y="{{ $y(max($o, $c)) }}" width="10" height="{{ round(max(1.5, abs($o - $c) * 1.75), 1) }}"/></g>
    @endforeach
    @if ($where !== 'anywhere')<path class="line" d="M{{ $x(6) }} {{ $y(44) }}H352"/><text x="{{ $x(6) - 8 }}" y="{{ $y(44) + 4 }}" text-anchor="end">{{ $where === 'level' ? 'Previous day low' : 'Last low' }}</text>@endif
    @if ($what === 'inside_break')<path class="line" d="M{{ $x($from) }} {{ $y($candles[$from][2]) }}H352"/><text x="350" y="{{ $y($candles[$from][2]) + 15 }}" text-anchor="end">Its high</text>@endif
    <circle class="now" cx="{{ $x($mark) }}" cy="{{ $y($candles[$mark][1]) }}" r="9"/>
    <text class="said" x="350" y="166" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['what']['plain'] as $v => $c)<li @if ($v === $what) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
</ul>
@foreach ($startNotes as $note)<p class="tg-st-help" data-note>{{ $note }}</p>@endforeach
