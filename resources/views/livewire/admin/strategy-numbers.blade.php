{{-- The full numbers of a backtest, a paper record or live trades ($stage), under its headline (net, trades, win rate): one grid that takes the columns it has room for. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;
    use App\Domain\Strategy\Support\BacktestNumbers;

    $u = $n['symbol'] ?? 'R';
    $m = fn ($v, $signed = true) => RuleDraftList::money($v === null ? null : (float) $v, $u, $signed);
    $pc = fn ($v) => $v === null ? '—' : ($v < 0 ? '−' : ($v > 0 ? '+' : '')).number_format(abs((float) $v), 1).'%';
    $tone = fn ($v) => $v > 0 ? 'text-emerald-600' : ($v < 0 ? 'text-rose-600' : 'text-slate-900');
    $open = fn ($only) => "\$dispatch('trades-show', { run: '{$list}', only: '{$only}' }); \$dispatch('open-modal', 'run-trades-{$list}')";
@endphp
<div class="@container border-t border-slate-100" @if ($job) wire:poll.1s="tick" @endif>
    @if ($n)
        <dl class="grid grid-cols-2 gap-px bg-slate-100 @xl:grid-cols-4 @4xl:grid-cols-6 [&_dt]:text-xs [&_dt]:text-slate-500 [&_dd]:font-mono [&_dd]:text-sm [&_dd]:tabular-nums">
            @if ($n['start'] !== null)
                <div class="bg-white px-4 py-2"><dt>Starting capital</dt><dd class="text-slate-900">{{ $m($n['start'], false) }}</dd></div>
                <div class="bg-white px-4 py-2"><dt>Final capital</dt><dd class="text-slate-900">{{ $m($n['final'], false) }}</dd></div>
                <div class="bg-white px-4 py-2"><dt>Return</dt><dd class="{{ $tone($n['return_pct']) }}">{{ $pc($n['return_pct']) }}</dd></div>
            @endif
            <div class="bg-white px-4 py-2"><dt>Won</dt><dd><button type="button" x-data x-on:click="{{ $open('win') }}" class="-my-2 min-h-11 text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700" aria-label="See the {{ $n['wins'] }} winning trades">{{ $n['wins'] }}</button></dd></div>
            <div class="bg-white px-4 py-2"><dt>Lost</dt><dd><button type="button" x-data x-on:click="{{ $open('loss') }}" class="-my-2 min-h-11 text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700" aria-label="See the {{ $n['losses'] }} losing trades">{{ $n['losses'] }}</button></dd></div>
            <div class="bg-white px-4 py-2"><dt>Max drawdown</dt><dd class="{{ $tone($n['fall']) }}">{{ $m($n['fall']) }}@if ($n['fall_pct'] !== null) <span class="whitespace-nowrap text-xs">{{ $pc($n['fall_pct']) }}</span>@endif</dd></div>
            @if ($n['start'] !== null)<div class="bg-white px-4 py-2"><dt title="Return a year ÷ max drawdown">Calmar, yearly</dt><dd class="text-slate-900">{{ $brief ? 'after a month' : ($n['return_to_fall'] === null ? '—' : ($n['return_to_fall'] < 0 ? '−' : '').number_format(abs($n['return_to_fall']), 2)) }}</dd></div>@endif
            <div class="bg-white px-4 py-2"><dt>Profit factor</dt><dd class="text-slate-900">{{ $n['profit_factor'] === null ? 'no losses' : number_format($n['profit_factor'], 2) }}</dd></div>
            <div class="bg-white px-4 py-2"><dt>Average per trade</dt><dd class="{{ $tone($n['per_trade']) }}">{{ $m($n['per_trade']) }}</dd></div>
            <div class="bg-white px-4 py-2"><dt>Average win</dt><dd class="{{ $tone($n['avg_win']) }}">{{ $m($n['avg_win']) }}</dd></div>
            <div class="bg-white px-4 py-2"><dt>Average loss</dt><dd class="{{ $tone($n['avg_loss']) }}">{{ $m($n['avg_loss']) }}</dd></div>
            <div class="bg-white px-4 py-2"><dt>Costs, in the result</dt><dd class="text-slate-900">{{ $n['costs'] === null ? 'included' : $m($n['costs'], false) }}</dd></div>
            <div class="bg-white px-4 py-2"><dt>Longest losing run</dt><dd class="text-slate-900">{{ $n['losing_run'] }} {{ \Illuminate\Support\Str::plural('trade', $n['losing_run']) }}</dd></div>
            <div class="bg-white px-4 py-2 @xl:col-span-3 {{ $n['start'] !== null ? '@4xl:col-span-5' : '' }}"><dt>{{ ['paper' => 'On paper', 'live' => 'Live'][$stage] ?? 'Tested' }}</dt><dd class="!font-sans text-slate-900">{{ BacktestNumbers::testDay($n['from_ms']) }} – {{ BacktestNumbers::testDay($n['to_ms'], true) }}{{ $brief ? '' : ', '.$n['per_week'].' trades a week' }}</dd>@if ($missed)<dd class="!font-sans !text-xs text-slate-500">{{ $missed }} of {{ $asked_days }} days had no usable option prices, so they are left out.</dd>@endif</div>
        </dl>
        @if ($inr)
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-slate-100 px-4 py-2 text-xs text-slate-500">
                <label for="cap-{{ $list }}">Change the capital ₹</label>
                <input id="cap-{{ $list }}" type="text" inputmode="numeric" wire:model.live.debounce.600ms="capital" placeholder="{{ $margin ? \App\Domain\StrategyCompiler\Blocks\IrRenderer::inr(round($margin)) : 'type an amount' }}" class="min-h-11 w-32 rounded-lg border border-slate-300 bg-white px-3 py-1 text-base text-slate-900 focus:border-primary-500 focus:ring-primary-500 sm:min-h-9 sm:text-sm">
                @if ($capital !== '')<button type="button" wire:click="useMargin" class="min-h-11 text-sm font-medium text-primary-600 hover:text-primary-700 sm:min-h-9">Use the margin</button>@endif
                <p class="min-w-0 basis-full" role="status">
                    @if ($job) Working out the margin…
                    @elseif ($margin === null) {{ $failed ? 'The margin could not be worked out just now. Type an amount to see the return.' : '' }}
                    @elseif ($short) <span class="text-amber-700">One trade needed {{ RuleDraftList::money($margin, '₹', false) }} of margin, more than this amount.</span>
                    @else The most margin one trade needed{{ $stage === 'backtest' ? '' : ' in the backtest, so the stages compare' }}: {{ RuleDraftList::money($margin, '₹', false) }}, our estimate at today's margin rates.
                    @endif
                </p>
            </div>
        @elseif ($n['start'] === null)
            <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">This rule has no trade size in money, so its result is in R (1 R = the risk of one trade) and has no return in %.</p>
        @endif
    @endif
</div>
