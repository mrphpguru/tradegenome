{{-- Try the same rule on another market (owner 23 Dec 2026 "Yah like it"; 24 Dec "yes add it [to NSE and MCX], in future
     we will add instruments"): one tap tests this exact version on another instrument of the same market pack, each its
     own official test; every result stays in the table, the losing ones too. A rule that can't move as it is (price
     points, a contract size of its own) gets a copy for that instrument instead. Rows come from config/market_packs.json. --}}
@php
    $fmt = fn ($v, $c) => $v === null ? '—' : ($c === 'R' ? ($v < 0 ? '−' : '+').number_format(abs((float) $v), 2).'R' : ($v < 0 ? '−' : '+').$c.number_format(abs((float) $v)));
    $fall = fn ($v, $c) => ($v === null || (float) $v == 0.0) ? '0' : ($c === 'R' ? '−'.number_format(abs((float) $v), 2).'R' : '−'.$c.number_format(abs((float) $v)));
    $busy = collect($same['rows'])->contains(fn ($r) => $r['state'] === 'busy');
    $others = collect($same['rows'])->skip(1)->filter(fn ($r) => $r['state'] !== 'coming')->count();
    $money = fn ($v, $unit) => $unit === 'inr' ? ($v < 0 ? '−' : '+').'₹'.\App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(abs(round($v))) : ($v < 0 ? '−' : '+').number_format(abs($v), 1).' R';
    $packName = ['nse' => 'NSE', 'mcx' => 'MCX', 'crypto' => 'crypto'][$same['pack']] ?? '';
@endphp
<section class="tg-st-card" aria-labelledby="sr1" @if ($busy) wire:poll.10s @endif>
    <h2 id="sr1">Try the same rule on another {{ $same['pack'] === 'crypto' ? 'market' : 'instrument' }}</h2>
    <p class="tg-st-help">One tap tests this exact rule on another {{ $packName }} {{ $same['pack'] === 'crypto' ? 'market' : 'instrument' }} over the same test window. Nothing in your rule changes. Each test is kept as its own result.</p>
    <table class="tg-st-table tg-st-table-tight">
        <tr><th scope="col">{{ $same['pack'] === 'crypto' ? 'Market' : 'Instrument' }}</th><th scope="col">Trades</th><th scope="col">Won</th><th scope="col">After<br>costs</th><th scope="col">Worst<br>fall</th></tr>
        @foreach ($same['rows'] as $r)
            <tr wire:key="same-{{ $r['asset'] ?? 'own' }}">
                <th scope="row">{{ $r['name'] }}@if ($r['from'])<small class="tg-st-from">{{ $r['from'] }} – {{ $r['to'] }}</small>@endif</th>
                @if ($r['state'] === 'done')
                    <td>{{ $r['trades'] }}</td>
                    <td>{{ $r['win_pct'] === null ? '—' : $r['win_pct'].'%' }}</td>
                    <td class="{{ ($r['net'] ?? 0) >= 0 ? 'up' : 'dn' }}"><span class="tg-nowrap">{{ $r['trades'] ? $fmt($r['net'], $r['symbol']) : '—' }}</span></td>
                    <td class="dn"><span class="tg-nowrap">{{ $r['trades'] ? $fall($r['fall'], $r['symbol']) : '—' }}</span></td>
                @elseif ($r['state'] === 'busy')
                    <td colspan="4">Testing… a few minutes</td>
                @elseif ($r['state'] === 'coming')
                    <td colspan="4"><span class="tg-st-soonchip">Coming soon</span></td>
                @elseif ($same['copy'] !== null)
                    <td colspan="4"><button type="button" class="tg-st-add" wire:click="copyFor('{{ $r['asset'] }}')">Make a copy for {{ $r['name'] }}</button></td>
                @else
                    <td colspan="4"><button type="button" class="tg-st-add" wire:click="testOn('{{ $r['market'] }}')" wire:loading.attr="disabled" wire:target="testOn">{{ $r['state'] === 'failed' ? 'Test again on' : 'Test on' }} {{ $r['name'] }}</button></td>
                @endif
            </tr>
            @if (($r['list'] ?? []) !== [])
                <tr wire:key="same-list-{{ $r['asset'] }}"><td colspan="5">
                    <details class="tg-st-more"><summary>{{ $r['name'] }}: its {{ count($r['list']) }} {{ count($r['list']) === 1 ? 'trade' : 'trades' }} ›</summary>
                        @include('livewire.admin.partials.builder-trades', ['trades' => $r['list'], 'money' => $money, 'keyp' => 'same-'.$r['asset']])
                    </details>
                </td></tr>
            @endif
        @endforeach
    </table>
    @error('same')<p class="tg-rv-err" role="alert">{{ $message }}</p>@enderror
    @if ($others === 0)
        <div class="tg-st-row"><span class="t">No other {{ $packName }} instrument can be tested yet. New ones show here by themselves as we add them.</span></div>
    @elseif ($same['copy'] === 'points')
        <div class="tg-st-row"><span class="t">Your rule has {{ count($same['points']) === 1 ? 'a setting' : 'settings' }} in price points, which mean a different size on another instrument. A copy for it opens where you set {{ count($same['points']) === 1 ? 'it' : 'them' }} again; this rule stays as it is.</span></div>
    @elseif ($same['copy'] === 'size')
        <div class="tg-st-row"><span class="t">Your rule trades a contract size of this instrument. A copy for another one opens on Step 1 with its main contract picked, so you can choose its size; this rule stays as it is.</span></div>
    @else
        <div class="tg-st-row"><span class="t">What carries over: every setting of this rule fits any {{ $same['pack'] === 'crypto' ? 'market' : 'instrument' }} as it is (no price points). Costs are each one's own.</span></div>
    @endif
    <div class="tg-st-row"><span class="t">Trying many and keeping the best can be luck. Every result stays in this table, the losing ones too.</span></div>
    <p class="tg-st-help">Tests run one at a time on the T40. Every one uses the same test window; one whose data starts later is tested from its first day. Under each name: the dates really tested.</p>
</section>
