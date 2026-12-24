{{-- Price action › Level (owner 24 Dec 2026, pictures trend-lines/levels approved): one sentence of pills, the levels to tap (the
     Mark Library's lists for this market), a picture of the chosen way, the rule read back in full, what each way means. --}}
@php
    $def = $blocks['level']['params'];
    $what = $ir['setup'][0]['params']['what'] ?? $def['what']['default'];
    $picked = (array) ($ir['setup'][0]['params']['items'] ?? []);
    $words = $vocabularyAll['timeframe_words'];
    $pill = fn (string $k) => ['path' => 'ir.setup.0.params.'.$k, 'spec' => $def[$k], 'only' => null, 'tfWords' => $words];
    $full = count($picked) >= $def['items']['max_items'];
    // the picture: closes of a made-up move, wicks that reach further, the start candle; the level sits at 82
    [$closes, $mark, $highs, $lows, $said] = match ($what) {
        'retest' => [[40, 34, 44, 52, 60, 70, 76, 90, 100, 106, 98, 88, 86, 96, 106, 114], 13, [], [12 => 81], 'Buy: came back, held'],
        'sweep' => [[40, 34, 44, 52, 48, 58, 66, 74, 79, 72, 60, 52, 44, 38, 30], 9, [8 => 92, 9 => 90], [], 'Sell: closed back below'],
        'bounce' => [[40, 34, 44, 52, 48, 58, 66, 74, 78, 70, 60, 52, 46, 38, 32], 9, [8 => 82], [], 'Sell: turned away'],
        default => [[40, 34, 44, 52, 48, 58, 66, 74, 78, 70, 64, 72, 88, 96, 92, 104, 112], 12, [8 => 82], [], 'Buy: closed above'],
    };
    $n = count($closes);
    $x = fn (int $i) => round(14 + $i * (332 / ($n - 1)), 1);
    $y = fn (float $p) => round(150 - ($p - 20) * 1.32, 1);
    $buy = str_starts_with($said, 'Buy');
@endphp
<div class="tg-st-line">
    <span>When price</span>@include('livewire.admin.partials.builder-pill', $pill('what'))<span>a level, on</span>@include('livewire.admin.partials.builder-pill', $pill('tf'))<span>candles</span>
</div>
<div class="tg-st-line" id="p-ir-setup-0-params-items" tabindex="-1">
    <span><b>Which levels count?</b> Tap the ones you want{{ $full ? ' ('.$def['items']['max_items'].' at most)' : '' }}. Any one of them can start the trade.</span>
</div>
@foreach (\App\Domain\StrategyCompiler\Blocks\MarkCatalog::levelGroups($ir['market'] ?? null) as $g)
    <div class="tg-st-chips tg-st-levels" role="group" aria-label="{{ $g['title'] }}" x-data="{ more: false }">
        <span>{{ $g['title'] }}</span>
        @foreach ($g['main'] + $g['more'] as $item => $label)
            @php $on = in_array($item, $picked, true); @endphp
            <button type="button" class="tg-st-pill" wire:key="lv-{{ $item }}" aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="toggleChoice('ir.setup.0.params.items', '{{ $item }}')"
                @disabled(! $on && $full) @if (! $on && isset($g['more'][$item])) x-show="more" x-cloak @endif>{{ $on ? '✓ ' : '' }}{{ $label }}</button>
        @endforeach
        @if ($g['more'] !== [])<button type="button" class="tg-st-pill" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Less' : '+ More'">+ More</button>@endif
    </div>
@endforeach
@if ($picked === [])<p class="tg-st-help">Tap at least one level: without one the trade has nothing to start from.</p>@endif
@if ($what !== 'bounce')
    <div x-data="{ more: false }">
        <button type="button" class="tg-st-add" x-on:click="more = ! more" :aria-expanded="more" x-text="more ? '− Fewer settings' : '+ More settings'">+ More settings</button>
        <div class="tg-st-line" x-show="more" x-cloak><span>A break counts at</span>@include('livewire.admin.partials.builder-pill', $pill('confirm'))<span>past the level</span></div>
    </div>
@endif
<svg class="tg-tl-pic" viewBox="0 14 360 156" role="img" aria-label="{{ $said }}: {{ $def['what']['plain'][$what]['means'] }}">
    @foreach ($closes as $i => $c)
        @php $o = $i ? $closes[$i - 1] : $c + 5; @endphp
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i) }} {{ $y($highs[$i] ?? max($o, $c) + 2) }}V{{ $y($lows[$i] ?? min($o, $c) - 2) }}"/><rect x="{{ $x($i) - 5 }}" y="{{ $y(max($o, $c)) }}" width="10" height="{{ round(max(1.5, abs($o - $c) * 1.32), 1) }}"/></g>
    @endforeach
    <path class="line" d="M8 {{ $y(82) }}H352"/><text x="10" y="{{ $y(82) - 7 }}">Previous day's high</text>
    <circle class="now" cx="{{ $x($mark) }}" cy="{{ $y($closes[$mark]) }}" r="9"/>
    <text class="said" x="{{ $buy ? 350 : 346 }}" y="{{ $buy ? 150 : 40 }}" text-anchor="end">{{ $said }}</text>
</svg>
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($def['what']['plain'] as $v => $c)<li @if ($v === $what) class="on" @endif><b>{{ $c['label'] }}</b>: {{ $c['means'] }}</li>@endforeach
</ul>
