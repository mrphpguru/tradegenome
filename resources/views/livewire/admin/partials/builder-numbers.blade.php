{{-- A crypto rule's backtest in money (owner 23 Dec 2026, mockup 122 v2 "after the test"; his metrics table): would it have
     made money, every number in one table, the bad days, and real or luck. From BacktestNumbers (read only, nothing stored).
     Return never shows without its period and worst fall. --}}
@php
    $n = $numbers;
    $c = $n['symbol'];
    $f = fn ($v, $dp = 0) => ($v < 0 ? '−' : '').$c.number_format(abs((float) $v), $dp);
    $s = fn ($v, $dp = 0) => ($v < 0 ? '−' : '+').$c.number_format(abs((float) $v), $dp);
    $p = fn ($v, $dp = 1) => ($v < 0 ? '−' : '+').number_format(abs((float) $v), $dp).'%';
    $r = fn ($v) => ($v < 0 ? '−' : '+').number_format(abs((float) $v), 2).'R';
    $big = $n['cost_pct'] !== null && $n['cost_pct'] >= $n['cost_warn_pct'];
    $d = fn ($ms, $end = false) => \App\Domain\Strategy\Support\BacktestNumbers::testDay($ms, $end);
@endphp
<section class="tg-st-card" aria-labelledby="nm1">
    <h2 id="nm1">Would it have made money?</h2>
    <p class="tg-st-help">{{ $d($n['from_ms']) }} – {{ $d($n['to_ms'], true) }}, in {{ $n['wallet'] }} money after fees and slippage{{ $n['compounds'] ? ', risk as a % of a wallet that grows and shrinks' : '' }}.</p>
    <x-tg.exam-hidden :hidden="$examHidden ?? null" :after="$examAfter ?? null" class="mb-3" />
    <x-tg.real-costs :result="($run ?? null)?->result ?? []" class="mb-3" />
    <ul class="tg-st-grid">
        <li><b class="{{ $n['net'] >= 0 ? 'up' : 'dn' }}">{{ $s($n['net']) }}</b>after costs</li>
        <li><b>{{ $n['trades'] }}</b>trades · {{ $n['per_week'] }} a week</li>
        <li><b>{{ $n['win_pct'] }}%</b>won @if ($n['avg_win_r'] !== null && $n['avg_loss_r'] !== null) · avg {{ $r($n['avg_win_r']) }} / {{ $r($n['avg_loss_r']) }}@endif</li>
        <li class="{{ $big ? 'warn' : '' }}"><b>{{ $f($n['costs']) }}</b>fees + slippage</li>
    </ul>
    @if ($big)
        <p class="tg-st-help" role="note"><b>Costs are large for this rule.</b> Fees and slippage took {{ $c }}{{ number_format($n['cost_pct']) }} of every {{ $c }}100 put at risk. The closer the stop, the bigger the position for the same risk, and the more it costs. A stop further from the entry makes this smaller.</p>
    @endif
    <svg class="tg-st-curve" viewBox="0 0 600 120" role="img" aria-label="Money in the wallet, trade by trade">
        <polyline points="{{ \App\Domain\Strategy\Support\BacktestNumbers::points($n['curve']) }}" />
    </svg>
    <p class="tg-st-help">Money in the wallet, trade by trade. Funding is not in these numbers yet<span class="tg-st-soonchip">being built</span></p>
</section>

<section class="tg-st-card" aria-labelledby="nm2">
    <h2 id="nm2">All the numbers</h2>
    <p class="tg-st-help">One table to compare rules.</p>
    <table class="tg-st-table">
        <tr><th scope="row">Test period</th><td>{{ $d($n['from_ms']) }} – {{ $d($n['to_ms'], true) }} ({{ $n['months'] }} {{ $n['months'] == 1 ? 'month' : 'months' }})</td></tr>
        <tr><th scope="row">Costs</th><td>fees + slippage in; funding not yet</td></tr>
        <tr><th scope="row">Starting → final money</th><td>{{ $f($n['start']) }} → {{ $f($n['final']) }}</td></tr>
        @if ($n['margin_max'] !== null)
            <tr><th scope="row">Margin a trade needs, at {{ $n['leverage'] }}×</th><td>{{ $f($n['margin_avg']) }} on average · {{ $f($n['margin_max']) }} at most</td></tr>
        @endif
        <tr><th scope="row">Return</th><td class="{{ $n['return_pct'] >= 0 ? 'up' : 'dn' }}">{{ $p($n['return_pct']) }} (about {{ $p($n['yearly_pct']) }} a year)</td></tr>
        <tr><th scope="row">Worst fall from a high</th><td class="dn">{{ $f($n['fall']) }} · {{ $p($n['fall_pct']) }}</td></tr>
        <tr><th scope="row">Yearly return ÷ worst fall</th><td>{{ $n['return_to_fall'] === null ? '—' : number_format($n['return_to_fall'], 1) }}</td></tr>
        <tr><th scope="row">Profit factor (won ÷ lost)</th><td>{{ $n['profit_factor'] === null ? 'no losses' : number_format($n['profit_factor'], 2) }}</td></tr>
        <tr><th scope="row">Trades · won · lost</th><td>{{ $n['trades'] }} · {{ $n['wins'] }} · {{ $n['losses'] }}</td></tr>
        <tr><th scope="row">Average win · average loss</th><td>{{ $n['avg_win'] === null ? '—' : $s($n['avg_win']) }} · {{ $n['avg_loss'] === null ? '—' : $s($n['avg_loss']) }}</td></tr>
        <tr><th scope="row">Average per trade</th><td>{{ $s($n['per_trade']) }} · {{ $r($n['per_trade_r']) }}</td></tr>
        <tr><th scope="row">Longest losing run · worst day</th><td>{{ $n['losing_run'] }} trades · {{ $f($n['worst_day']) }}</td></tr>
        @if ($n['sealed'])
            <tr><th scope="row">Last 2 months, kept apart</th><td>{{ $n['sealed']['money'] === null ? '—' : $s($n['sealed']['money']) }} on {{ $n['sealed']['trades'] }} trades</td></tr>
        @endif
        @if ($n['random_beaten_pct'] !== null)
            <tr><th scope="row">Beats random trades, same risk</th><td>{{ round((float) $n['random_beaten_pct']) }} of 100</td></tr>
        @endif
    </table>
</section>

<section class="tg-st-card" aria-labelledby="nm3">
    <h2 id="nm3">Can you live with the bad days?</h2>
    <p class="tg-st-help">What hurt most in the test, in your money.</p>
    <ul class="tg-st-grid">
        <li class="warn"><b class="dn">{{ $f($n['fall']) }}</b>worst fall from a high</li>
        <li><b>{{ $n['losing_run'] }}</b>losses in a row</li>
        <li><b class="dn">{{ $f($n['worst_day']) }}</b>worst day</li>
        <li class="{{ $n['liquidated'] ? 'warn' : '' }}"><b>{{ $n['liquidated'] ? $n['liquidated'].' trades' : 'never' }}</b>{{ $n['liquidated'] ? 'stop past liquidation' : 'liquidation' }} at {{ $n['leverage'] }}×</li>
    </ul>
</section>

<section class="tg-st-card" aria-labelledby="nm4">
    <h2 id="nm4">Is it real or luck?</h2>
    @if ($n['random_beaten_pct'] !== null)
        <div class="tg-st-row"><span class="t">Beats <b>{{ round((float) $n['random_beaten_pct']) }}%</b> of 1,000 random trades with the same risk</span></div>
    @endif
    @if ($n['sealed'])
        <div class="tg-st-row"><span class="t">Last 2 months, kept apart until now: <b>{{ $n['sealed']['money'] === null ? '—' : $s($n['sealed']['money']) }}</b> on {{ $n['sealed']['trades'] }} trades</span></div>
    @endif
    @if ($n['sessions'] !== [])
        <div class="tg-st-row"><span class="t">By session: @foreach ($n['sessions'] as $ses => $v){{ $ses }} {{ $s($v) }}@if (! $loop->last) · @endif @endforeach</span></div>
    @endif
    @if ($n['second'])
        <div class="tg-st-row"><span class="t">Same rule on {{ strtoupper($n['second']['market']) }}: <b>{{ $n['second']['money'] === null ? '—' : $s($n['second']['money']) }}</b> on {{ $n['second']['trades'] }} trades</span></div>
    @endif
</section>
