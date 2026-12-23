{{-- Try the same rule on another market (owner 23 Dec 2026, "Yah like it" on the picture): one tap tests this exact
     version on another crypto market, each its own official test; every result stays in the table, the losing ones too.
     A rule with price-point settings gets a copy for that market instead (they mean a different size there). --}}
@php
    $money = fn ($v, $c) => $v === null ? '—' : ($v < 0 ? '−' : '+').$c.number_format(abs((float) $v));
    $fall = fn ($v, $c) => $v === null ? '—' : '−'.$c.number_format(abs((float) $v));
    $busy = collect($same['rows'])->contains(fn ($r) => $r['state'] === 'busy');
@endphp
<section class="tg-st-card" aria-labelledby="sr1" @if ($busy) wire:poll.10s @endif>
    <h2 id="sr1">Try the same rule on another market</h2>
    <p class="tg-st-help">One tap tests this exact rule on another market over all our data for it. Nothing in your rule changes. Each test is kept as its own result.</p>
    <table class="tg-st-table">
        <tr><th scope="col">Market</th><th scope="col">Trades</th><th scope="col">Won</th><th scope="col">After<br>costs</th><th scope="col">Worst<br>fall</th></tr>
        @foreach ($same['rows'] as $r)
            <tr wire:key="same-{{ $r['market'] ?? 'own' }}">
                <th scope="row">{{ $r['name'] }}</th>
                @if ($r['state'] === 'done')
                    <td>{{ $r['trades'] }}</td>
                    <td>{{ $r['win_pct'] === null ? '—' : $r['win_pct'].'%' }}</td>
                    <td class="{{ ($r['net'] ?? 0) >= 0 ? 'up' : 'dn' }}"><span class="tg-nowrap">{{ $r['trades'] ? $money($r['net'], $r['symbol']) : '—' }}</span></td>
                    <td class="dn"><span class="tg-nowrap">{{ $r['trades'] ? $fall($r['fall'], $r['symbol']) : '—' }}</span></td>
                @elseif ($r['state'] === 'busy')
                    <td colspan="4">Testing… a few minutes</td>
                @elseif ($same['points'] !== [])
                    <td colspan="4"><button type="button" class="tg-st-add" wire:click="copyFor('{{ $r['asset'] }}')">Make a copy for {{ $r['name'] }}</button></td>
                @else
                    <td colspan="4"><button type="button" class="tg-st-add" wire:click="testOn('{{ $r['market'] }}')" wire:loading.attr="disabled" wire:target="testOn">{{ $r['state'] === 'failed' ? 'Test again on' : 'Test on' }} {{ $r['name'] }}</button></td>
                @endif
            </tr>
        @endforeach
    </table>
    @error('same')<p class="tg-rv-err" role="alert">{{ $message }}</p>@enderror
    @if ($same['points'] !== [])
        <div class="tg-st-row"><span class="t">Your rule has {{ count($same['points']) === 1 ? 'a setting' : 'settings' }} in price points, which mean a different size on another market. A copy for that market opens where you set {{ count($same['points']) === 1 ? 'it' : 'them' }} again; this rule stays as it is.</span></div>
    @else
        <div class="tg-st-row"><span class="t">What carries over: every setting of this rule fits any market as it is (no price points). Fees are each market's own.</span></div>
    @endif
    <div class="tg-st-row"><span class="t">Trying many markets and keeping the best can be luck. Every result stays in this table, the losing ones too.</span></div>
    <p class="tg-st-help">Tests run one at a time on the T40. Each market is tested over all the data we hold for it.</p>
</section>
