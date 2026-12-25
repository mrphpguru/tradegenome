{{-- At a time › Session (owner 25 Dec 2026, "start a trade at Tokyo after IB", pictures session-start/ approved): a session of the
     catalog by name, then its open, the end of its first hour (IB), or a close past that hour's high or low. $bySession from the parent. --}}
@php
    $C = \App\Domain\MarketData\Sessions\SessionCatalog::class;
    $s = $bySession['session'];
    $when = $bySession['when'];
    $city = $s['tz'] === 'Asia/Kolkata' ? 'IST' : str_replace('_', ' ', substr((string) strrchr('/'.$s['tz'], '/'), 1));
    $clock = fn (string $t) => $t.' '.$city.($city === 'IST' ? '' : ' ('.$C::istAllYear($t, $s['tz']).')');
    $choices = [
        'open' => ['when it opens', $clock($s['open'])],
        'after' => ['when the first hour is over', $clock($s['ib_end']).', wherever price is'.($fixed ? '' : '. You pick buy or sell'.($crypto ? ' next' : ''))],
        'break' => ['when price breaks the first hour', 'waits for a candle to close outside its high or low'.($fixed ? '' : '. The break picks buy or sell')],
    ];
    // the picture: open and close of each candle; the first four are the first hour, its high at 82 and low at 40
    $bars = $when === 'break' ? [[60, 66], [66, 78], [78, 46], [46, 62], [62, 70], [70, 64], [64, 76], [76, 95], [95, 102], [102, 98], [98, 108]]
        : [[60, 66], [66, 78], [78, 46], [46, 62], [62, 70], [70, 64], [64, 72], [72, 78], [78, 74], [74, 84], [84, 90]];
    $w = 332 / 11;
    $x = fn (float $i) => round(14 + $i * $w, 1);
    $y = fn (float $p) => round(150 - ($p - 20) * 1.2, 1);
    $moves = str_contains($C::istAllYear($s['open'], $s['tz']), 'summer');
@endphp
<div class="tg-st-line">
    <span>In the</span>
    <label class="sr-only" for="st-session">Session</label>
    <select id="st-session" class="tg-st-pill" wire:key="session-{{ $s['id'] }}" x-on:change="$wire.startSession($event.target.value, document.getElementById('st-session-when').value)">
        @foreach ($C::sessionStarts($ir['market'] ?? null) as $o)<option value="{{ $o['id'] }}" @selected($o['id'] === $s['id'])>{{ $o['name'] }}</option>@endforeach
    </select>
    <span>session, start</span>
    <label class="sr-only" for="st-session-when">When</label>
    <select id="st-session-when" class="tg-st-pill" wire:key="when-{{ $when }}" x-on:change="$wire.startSession(document.getElementById('st-session').value, $event.target.value)">
        @foreach ($choices as $v => $c)<option value="{{ $v }}" @selected($v === $when)>{{ $c[0] }}</option>@endforeach
    </select>
    @if ($when === 'break')
        <span>on</span>
        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.setup.0.params.tf', 'spec' => $blocks['level']['params']['tf'], 'only' => null, 'timeframes' => $SB::sessionTfs($s), 'tfWords' => $vocabularyAll['timeframe_words']])
        <span>candles</span>
    @endif
    <span>on</span>
    @include('livewire.admin.partials.builder-days', ['shut' => ['sat', 'sun']])
</div>
<svg class="tg-tl-pic" viewBox="0 12 360 136" role="img" aria-label="{{ $s['name'] }}: {{ $choices[$when][0] }}">
    <rect class="band" x="{{ $x(0) }}" y="{{ $y(82) }}" width="{{ round(4 * $w, 1) }}" height="{{ $y(40) - $y(82) }}"/>
    @foreach ($bars as $i => [$o, $c])
        <g class="{{ $c >= $o ? 'up' : 'dn' }}"><path d="M{{ $x($i + .5) }} {{ $y($i === 1 ? 82 : max($o, $c) + 2) }}V{{ $y($i === 2 ? 40 : min($o, $c) - 2) }}"/><rect x="{{ $x($i + .5) - 6 }}" y="{{ $y(max($o, $c)) }}" width="12" height="{{ round(abs($o - $c) * 1.2, 1) }}" rx="1"/></g>
    @endforeach
    <text x="14" y="{{ $y(82) - 22 }}">{{ $s['name'] }} first hour (IB)</text>
    <text x="14" y="{{ $y(82) - 9 }}">{{ $s['open'] }}–{{ $s['ib_end'] }} {{ $city }}</text>
    @if ($when === 'break')
        <path class="line" d="M{{ $x(4) }} {{ $y(82) }}H352M{{ $x(4) }} {{ $y(40) }}H352"/>
        <text x="350" y="{{ $y(40) + 14 }}" text-anchor="end">Low: a close below = sell</text>
        <circle class="now" cx="{{ $x(7.5) }}" cy="{{ $y(95) }}" r="9"/>
        <text class="said" x="350" y="{{ $y(120) }}" text-anchor="end">Buy: closed above</text>
    @else
        @php $at = $when === 'open' ? 0 : 4; @endphp
        <path class="line" d="M{{ $x($at) }} {{ $y(80) }}V{{ $y(28) }}"/>
        <text class="said" x="{{ $x($at) + ($at ? 6 : 0) }}" y="{{ $at ? $y(98) : $y(24) }}">Start here: {{ $s[$when === 'open' ? 'open' : 'ib_end'] }} {{ $city }}</text>
    @endif
</svg>
@include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-'])
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($choices as $v => $c)<li @if ($v === $when) class="on" @endif><b>{{ $c[0] }}</b>: {{ $c[1] }}</li>@endforeach
</ul>
@if ($city !== 'IST')<p class="tg-st-help">Follows {{ $s['name'] }}'s own clock{{ $moves ? ", so the IST time moves when {$s['name']} changes its clocks." : ', which never changes: the same IST time all year.' }}</p>@endif
