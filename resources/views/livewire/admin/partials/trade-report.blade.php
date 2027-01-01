{{-- Phase 1 trade report (owner 1 Jan 2027): why this rule's trades lose and win, learning days only (App\Domain\Strategy\Support\TradeReport). --}}
@php
    $r = fn ($v) => ($v < 0 ? '−' : '+').number_format(abs((float) $v), 1).'R';
    $tone = fn ($v) => $v > 0 ? 'text-emerald-700' : ($v < 0 ? 'text-rose-700' : 'text-slate-600');
@endphp
<section class="{{ $card }}" aria-labelledby="trade-report-h" x-data="{ all: false }">
    <div class="px-4 pt-3">
        <h3 id="trade-report-h" class="text-base font-semibold text-slate-900">Why it wins, why it loses</h3>
        <p class="text-sm text-slate-600">{{ $report['trades'] }} trades on the learning days, {{ $r($report['net_r']) }}, {{ $report['won'] }}% won.
            @if ($report['hidden']) The {{ $report['hidden'] }} {{ \Illuminate\Support\Str::plural('trade', $report['hidden']) }} on the exam days are never in this report.@endif
            It explains; it changes nothing in the rule.</p>
        @if ($report['recorded'] && ! ($report['context'] ?? false))
            <p class="mt-1 text-sm text-amber-800">The market around each trade (last session, candle size, trend, volatility) was not recorded for this backtest yet.</p>
        @endif
        @if (! $report['recorded'])
            <p class="mt-1 text-sm text-amber-800">This backtest was made before the level and the best move were recorded. Backtest it again to see them.</p>
        @endif
        @if ($report['worst'] || $report['best'])
            <ul class="mt-2 space-y-1 text-sm">
                @if ($w = $report['worst'])<li><b class="font-semibold text-rose-700">Loses most:</b> {{ $w['split'] }} {{ $w['key'] }}, {{ $r($w['r']) }} on {{ $w['n'] }} trades ({{ $w['won'] }}% won)</li>@endif
                @if ($b = $report['best'])<li><b class="font-semibold text-emerald-700">Wins most:</b> {{ $b['split'] }} {{ $b['key'] }}, {{ $r($b['r']) }} on {{ $b['n'] }} trades ({{ $b['won'] }}% won)</li>@endif
            </ul>
            <p class="mt-1 text-xs text-slate-500">Only groups of {{ \App\Domain\Strategy\Support\TradeReport::MIN_ROW }} trades or more count here. One year of trades split many ways will show some patterns by luck: a pattern is a lead to test, not a rule.</p>
        @endif
    </div>
    <div class="grid grid-cols-1 gap-3 px-4 py-3 sm:grid-cols-2">
        @foreach ($report['splits'] as $name => $rows)
            <table class="w-full text-sm">
                <caption class="pb-1 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $name }}</caption>
                <thead class="sr-only"><tr><th>Group</th><th>Trades</th><th>Result</th><th>Won</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-t border-slate-100 {{ $row['n'] < \App\Domain\Strategy\Support\TradeReport::MIN_ROW ? 'text-slate-400' : '' }}">
                            <th scope="row" class="py-1 pr-2 text-left font-normal">{{ $row['key'] }}</th>
                            <td class="py-1 pr-2 text-right font-mono tabular-nums">{{ $row['n'] }}</td>
                            <td class="py-1 pr-2 text-right font-mono tabular-nums {{ $row['n'] < \App\Domain\Strategy\Support\TradeReport::MIN_ROW ? '' : $tone($row['r']) }}">{{ $r($row['r']) }}</td>
                            <td class="py-1 text-right font-mono tabular-nums">{{ $row['won'] }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    </div>
    <div class="border-t border-slate-100 px-4 py-2">
        <button type="button" x-on:click="all = ! all" x-bind:aria-expanded="all" class="min-h-11 text-sm text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700">
            <span x-show="! all">Show every trade ({{ count($report['list']) }})</span><span x-show="all" x-cloak>Hide the trades</span>
        </button>
        <div x-show="all" x-cloak class="overflow-x-auto">
            <table class="w-full min-w-[44rem] text-sm">
                <thead><tr class="text-left text-xs text-slate-500"><th class="py-1 pr-2 font-medium">Entry (IST)</th><th class="py-1 pr-2 font-medium">Side</th>@if ($report['recorded'])<th class="py-1 pr-2 font-medium">Level or zone</th>@endif<th class="py-1 pr-2 font-medium">How it ended</th>@if ($report['recorded'])<th class="py-1 pr-2 text-right font-medium">Best move</th>@endif<th class="py-1 pr-2 text-right font-medium">Minutes</th>@if ($report['context'] ?? false)<th class="py-1 pr-2 font-medium">Market around it</th>@endif<th class="py-1 text-right font-medium">Result</th></tr></thead>
                <tbody>
                    @foreach ($report['list'] as $t)
                        <tr class="border-t border-slate-100">
                            <td class="py-1 pr-2 whitespace-nowrap">{{ $t['when'] }}</td><td class="py-1 pr-2">{{ $t['side'] }}</td>
                            @if ($report['recorded'])<td class="py-1 pr-2">{{ $t['level'] }}</td>@endif
                            <td class="py-1 pr-2">{{ $t['ended'] }}</td>
                            @if ($report['recorded'])<td class="py-1 pr-2 text-right font-mono tabular-nums">{{ $t['mfe'] === null ? '—' : '+'.number_format($t['mfe'], 1).'R' }}</td>@endif
                            <td class="py-1 pr-2 text-right font-mono tabular-nums">{{ $t['mins'] ?? '—' }}</td>
                            @if ($report['context'] ?? false)<td class="py-1 pr-2 text-xs text-slate-600">{{ $t['around'] }}</td>@endif
                            <td class="py-1 text-right font-mono tabular-nums {{ $tone($t['r']) }}">{{ $r($t['r']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
