{{-- At a time › Session (owner 25 Dec 2026, "start a trade at Tokyo after IB", pictures session-start/ approved): a session of the
     catalog by name (every one it has for this market), then its open or end, the end of its first hour (IB), or a close past
     that hour's or the ended session's high or low. $bySession from the parent. --}}
@php
    $C = \App\Domain\MarketData\Sessions\SessionCatalog::class;
    $s = $bySession['session'];
    $when = $bySession['when'];
    $breaks = in_array($when, ['break', 'range'], true);
    $ended = in_array($when, ['over', 'range'], true);
    $city = $C::city($s['tz']);
    $clock = fn (string $t, string $tz) => $t.' '.$C::city($tz).($tz === 'Asia/Kolkata' ? '' : ' ('.$C::istAllYear($t, $tz).')');
    $ib = $s['ib'] ? 'first hour (IB)' : 'first hour';
    $youPick = $fixed ? '' : '. You pick buy or sell'.($crypto ? ' next' : '');
    $itPicks = $fixed ? '' : '. The break picks buy or sell';
    $choices = array_intersect_key([
        'open' => [$s['ib'] ? 'when it opens' : 'when it starts', $clock($s['open'], $s['tz'])],
        'after' => ["when its {$ib} is over", $clock($s['ib_end'], $s['tz']).', wherever price is'.$youPick],
        'break' => ["when price breaks its {$ib}", 'waits for a candle to close outside its high or low'.$itPicks],
        'over' => ['when it is over', $clock($s['close'], $s['close_tz']).', wherever price is'.$youPick],
        'range' => ['when it is over and price breaks its high or low', "waits for a candle to close outside the whole range, until the trading day ends{$itPicks}"],
    ], array_flip($C::sessionWhens($s)));
    $groups = collect($C::sessionStarts($ir['market'] ?? null))->sortBy(fn ($o) => $o['ib'] === null)->groupBy(fn ($o) => $o['ib'] ? 'Sessions' : 'Parts of the day');
    // the picture: open and close of each candle; the first four are the first hour (or the whole session once it is over), its high at 82 and low at 40
    $bars = $breaks ? [[60, 66], [66, 78], [78, 46], [46, 62], [62, 70], [70, 64], [64, 76], [76, 95], [95, 102], [102, 98], [98, 108]]
        : [[60, 66], [66, 78], [78, 46], [46, 62], [62, 70], [70, 64], [64, 72], [72, 78], [78, 74], [74, 84], [84, 90]];
    $w = 332 / 11;
    $x = fn (float $i) => round(14 + $i * $w, 1);
    $y = fn (float $p) => round(150 - ($p - 20) * 1.2, 1);
    $moves = str_contains($C::istAllYear($s['open'], $s['tz']).$C::istAllYear($s['close'], $s['close_tz']), 'summer');
@endphp
{{-- the tapped session, known to the page before the server answers: a start picked right after it keeps that session --}}
<input type="hidden" id="st-session" value="{{ $s['id'] }}" wire:key="on-{{ $s['id'] }}-{{ $when }}">
@foreach ($groups as $title => $list)
    <p class="tg-st-help">{{ $title }}</p>
    <div class="tg-st-chips" role="group" aria-label="{{ $title }}">
        @foreach ($list as $o)
            @php $ist = $C::clock(['session' => $o['id']], 'Asia/Kolkata'); @endphp
            <button type="button" class="tg-st-pill" data-session="{{ $o['id'] }}" aria-pressed="{{ $o['id'] === $s['id'] ? 'true' : 'false' }}"
                wire:key="session-{{ $o['id'] }}" x-on:click="document.getElementById('st-session').value = '{{ $o['id'] }}'; $wire.startSession('{{ $o['id'] }}', document.getElementById('st-session-when').value)">{{ $o['id'] === $s['id'] ? '✓ ' : '' }}{{ $o['name'] }} <small>{{ $ist['from'] }}–{{ $ist['to'] }} IST</small></button>
        @endforeach
    </div>
@endforeach
<div class="tg-st-line">
    <label for="st-session-when">Start</label>
    <select id="st-session-when" class="tg-st-pill" wire:key="when-{{ $s['id'] }}-{{ $when }}" x-on:change="$wire.startSession(document.getElementById('st-session').value, $event.target.value)">
        @foreach ($choices as $v => $c)<option value="{{ $v }}" @selected($v === $when)>{{ $c[0] }}</option>@endforeach
    </select>
    @if ($breaks)
        <span>on</span>
        @include('livewire.admin.partials.builder-pill', ['path' => 'ir.setup.0.params.tf', 'spec' => $blocks['level']['params']['tf'], 'only' => null, 'timeframes' => $SB::sessionTfs($s, $when), 'tfWords' => $vocabularyAll['timeframe_words']])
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
    <text x="14" y="{{ $y(82) - 22 }}">{{ $s['name'] }}{{ $ended ? '' : ', '.$ib }}</text>
    <text x="14" y="{{ $y(82) - 9 }}">{{ $s['open'] }}{{ $ended && $s['close_tz'] !== $s['tz'] ? ' '.$city : '' }}–{{ $ended ? $s['close'].' '.$C::city($s['close_tz']) : $s['ib_end'].' '.$city }}</text>
    @if ($breaks)
        <path class="line" d="M{{ $x(4) }} {{ $y(82) }}H352M{{ $x(4) }} {{ $y(40) }}H352"/>
        <text x="350" y="{{ $y(40) + 14 }}" text-anchor="end">Low: a close below = sell</text>
        <circle class="now" cx="{{ $x(7.5) }}" cy="{{ $y(95) }}" r="9"/>
        <text class="said" x="350" y="{{ $y(120) }}" text-anchor="end">Buy: closed above</text>
    @else
        @php $at = $when === 'open' ? 0 : 4; @endphp
        <path class="line" d="M{{ $x($at) }} {{ $y(80) }}V{{ $y(28) }}"/>
        <text class="said" x="{{ $x($at) + ($at ? 6 : 0) }}" y="{{ $at ? $y(98) : $y(24) }}">Start here: {{ $ended ? $s['close'].' '.$C::city($s['close_tz']) : $s[$when === 'open' ? 'open' : 'ib_end'].' '.$city }}</text>
    @endif
</svg>
@include('livewire.admin.partials.builder-clock', ['field' => 'f-ir-setup-0-'])
<p class="tg-st-story tg-st-said" data-said><b>Start the trade</b> when {{ $plainStart }}.</p>
<ul class="tg-st-means">
    @foreach ($choices as $v => $c)<li @if ($v === $when) class="on" @endif><b>{{ $c[0] }}</b>: {{ $c[1] }}</li>@endforeach
</ul>
@if ($city !== 'IST')<p class="tg-st-help">Follows {{ collect([$city, $C::city($s['close_tz'])])->unique()->implode(' and ') }} time{{ $moves ? ', so the IST time moves with its summer time.' : ', which never changes: the same IST time all year.' }}@if ($s['shut']) The market closes when it ends, so it has no start after that.@endif</p>@endif
