<div class="space-y-5">
    @if ($test === null)
        {{-- ── Deploy workflow ─────────────────────────────── --}}
        @if (! $runnable)
            <div class="rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm text-amber-800">
                This strategy isn't runnable yet (rules unsupported or no data), so it can't be deployed forward.
            </div>
        @else
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-sm font-semibold text-slate-900">Deploy forward test</h3>
                <p class="mt-0.5 text-xs text-slate-500">Freezes the ruleset and cost model, captures the in-sample backtest as the baseline, and tracks live candles from the deploy date.</p>

                <div class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                    <label class="block">
                        <span class="text-xs font-medium text-slate-500">Initial capital (₹)</span>
                        <input type="number" wire:model="capital" min="0" step="1000" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    </label>
                    <label class="block">
                        <span class="text-xs font-medium text-slate-500">Deploy date</span>
                        <input type="date" wire:model="deployDate" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    </label>
                    <label class="block">
                        <span class="text-xs font-medium text-slate-500">Brokerage / order</span>
                        <input type="number" wire:model="brokerage" min="0" step="1" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    </label>
                    <label class="block">
                        <span class="text-xs font-medium text-slate-500">STT (bps)</span>
                        <input type="number" wire:model="sttBps" min="0" step="0.05" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    </label>
                    <label class="block">
                        <span class="text-xs font-medium text-slate-500">Slippage (bps)</span>
                        <input type="number" wire:model="slippageBps" min="0" step="0.1" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    </label>
                </div>

                <button type="button" wire:click="deploy" wire:loading.attr="disabled" wire:target="deploy"
                    class="mt-4 inline-flex items-center gap-2 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:opacity-60">
                    <svg wire:loading.remove wire:target="deploy" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3.105 2.289a.75.75 0 00-.826.95l1.414 4.926A1.5 1.5 0 005.135 9.25h6.115a.75.75 0 010 1.5H5.135a1.5 1.5 0 00-1.442 1.085l-1.414 4.926a.75.75 0 00.826.95 28.897 28.897 0 0015.293-7.155.75.75 0 000-1.114A28.897 28.897 0 003.105 2.289z"/></svg>
                    <svg wire:loading wire:target="deploy" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                    <span wire:loading.remove wire:target="deploy">Deploy Forward Test</span>
                    <span wire:loading wire:target="deploy">Deploying…</span>
                </button>
            </section>
        @endif
    @else
        {{-- ── Operational header ──────────────────────────── --}}
        @php
            $net = $latest !== null ? (float) $latest->net_return_pct : null;
            $dd = $latest !== null ? (float) $latest->net_max_drawdown_pct : null;
            $netDelta = ($comparison['netReturn']['baseline'] !== null && $comparison['netReturn']['forward'] !== null)
                ? $comparison['netReturn']['forward'] - $comparison['netReturn']['baseline'] : null;
        @endphp
        <section @class([
            'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm border-l-4',
            'border-l-emerald-400' => $net !== null && $net >= 0,
            'border-l-rose-400' => $net !== null && $net < 0,
            'border-l-slate-200' => $net === null,
        ])>
            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 text-sm">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span @class([
                        'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium',
                        'bg-emerald-50 text-emerald-700' => $test->status->isLive(),
                        'bg-slate-100 text-slate-600' => ! $test->status->isLive(),
                    ])>
                        <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $test->status->isLive(), 'bg-slate-400' => ! $test->status->isLive()])></span>
                        {{ $test->status->label() }}
                    </span>
                    <span class="text-slate-500">Deployed {{ $test->deployedAt()->toDateString() }}</span>
                    <span class="text-slate-300">·</span>
                    <span class="text-slate-500">Last snapshot {{ $latest?->as_of_date?->toDateString() ?? '—' }}</span>
                </div>

                {{-- Lifecycle controls --}}
                <div class="flex items-center gap-2">
                    @if ($test->status->value === 'active')
                        <button type="button" wire:click="pause" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-slate-600 hover:bg-slate-50">Pause</button>
                    @elseif ($test->status->value === 'paused')
                        <button type="button" wire:click="resume" class="rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700 hover:bg-emerald-100">Resume</button>
                    @endif
                    @if ($test->status->value !== 'stopped')
                        <button type="button" wire:click="stopTest" wire:confirm="Stop this forward test for good? Its history is kept but it won't update again."
                            class="rounded-md border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-700 hover:bg-rose-100">Stop</button>
                    @endif
                </div>
            </div>

            <div class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Net return</div>
                    <div @class(['mt-1 font-mono text-2xl font-semibold tabular-nums', 'text-emerald-700' => $net !== null && $net >= 0, 'text-rose-700' => $net !== null && $net < 0, 'text-slate-400' => $net === null])>
                        {{ $net === null ? '—' : ($net >= 0 ? '+' : '').number_format($net, 2).'%' }}
                    </div>
                </div>
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Max drawdown</div>
                    <div @class([
                        'mt-1 font-mono text-2xl font-semibold tabular-nums',
                        'text-slate-700' => $dd === null || $dd <= 5,
                        'text-amber-600' => $dd !== null && $dd > 5 && $dd <= 15,
                        'text-rose-700' => $dd !== null && $dd > 15,
                    ])>{{ $dd === null ? '—' : number_format($dd, 2).'%' }}</div>
                </div>
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">vs Backtest</div>
                    <div @class(['mt-1 font-mono text-2xl font-semibold tabular-nums', 'text-emerald-700' => $netDelta !== null && $netDelta >= 0, 'text-rose-700' => $netDelta !== null && $netDelta < 0, 'text-slate-400' => $netDelta === null])>
                        @if ($netDelta !== null){{ $netDelta >= 0 ? '▲' : '▼' }} {{ ($netDelta >= 0 ? '+' : '').number_format($netDelta, 2) }} pp @else — @endif
                    </div>
                </div>
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Position</div>
                    <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-slate-700">{{ $latest?->open_position ? '1 open' : 'flat' }}</div>
                </div>
            </div>
        </section>

        {{-- ── Kill-switch monitor (your pre-registered exit lines) ── --}}
        @if ($killSwitches->isMonitored())
            <section @class([
                'rounded-2xl border p-5 shadow-sm',
                'border-rose-300 bg-rose-50' => $killSwitches->anyBreached,
                'border-slate-200 bg-white' => ! $killSwitches->anyBreached,
            ])>
                <div class="flex items-center justify-between">
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Your kill-switches</h3>
                    @if ($killSwitches->anyBreached)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-bold text-rose-700">⚠ BREACHED — consider stopping</span>
                    @elseif (! $killSwitches->sufficientSample)
                        <span class="text-xs text-slate-400">watching · n={{ $killSwitches->trades }} (need {{ $killSwitches->minTrades }})</span>
                    @else
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">✓ all clear</span>
                    @endif
                </div>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($killSwitches->switches as $sw)
                                <tr>
                                    <td class="py-1.5 pr-4 text-slate-600">{{ $sw['label'] }}</td>
                                    <td class="px-3 py-1.5 font-mono text-xs text-slate-400">{{ $sw['threshold'] }}</td>
                                    <td class="px-3 py-1.5 text-right font-mono text-xs text-slate-700">{{ $sw['actual'] }}</td>
                                    <td class="py-1.5 pl-3 text-right">
                                        @if ($sw['breached'])
                                            <span class="text-xs font-semibold text-rose-700">✗ breached</span>
                                        @else
                                            <span class="text-xs text-emerald-700">✓</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($killSwitches->anyBreached)
                    <button type="button" wire:click="stopTest" wire:confirm="Stop this forward test? It breached your own kill-switches."
                        class="mt-3 rounded-lg bg-rose-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-rose-700">Stop this test</button>
                @endif
            </section>
        @endif

        {{-- ── Backtest vs Forward ─────────────────────────── --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Backtest vs Forward</h3>
            <div class="mt-3 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            <th class="py-1.5 pr-4"></th>
                            <th class="px-4 py-1.5 text-right">Baseline</th>
                            <th class="px-4 py-1.5 text-right">Forward</th>
                            <th class="px-4 py-1.5 text-right">Delta</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ([
                            ['label' => 'Win Rate', 'key' => 'winRate', 'suffix' => '%', 'dp' => 1],
                            ['label' => 'Net Return', 'key' => 'netReturn', 'suffix' => '%', 'dp' => 2],
                            ['label' => 'Trade Count', 'key' => 'tradeCount', 'suffix' => '', 'dp' => 0],
                        ] as $row)
                            @php($base = $comparison[$row['key']]['baseline'])
                            @php($fwd = $comparison[$row['key']]['forward'])
                            @php($delta = ($base !== null && $fwd !== null) ? $fwd - $base : null)
                            <tr>
                                <td class="py-2 pr-4 font-medium text-slate-700">{{ $row['label'] }}</td>
                                <td class="px-4 py-2 text-right font-mono text-xs tabular-nums text-slate-600">{{ $base === null ? '—' : number_format($base, $row['dp']).$row['suffix'] }}</td>
                                <td class="px-4 py-2 text-right font-mono text-xs tabular-nums text-slate-900">{{ $fwd === null ? '—' : number_format($fwd, $row['dp']).$row['suffix'] }}</td>
                                <td @class(['px-4 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $delta !== null && $delta >= 0, 'text-rose-700' => $delta !== null && $delta < 0, 'text-slate-400' => $delta === null])>
                                    {{ $delta === null ? '—' : ($delta >= 0 ? '+' : '').number_format($delta, $row['dp']).($row['suffix'] === '%' ? ' pp' : '') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-[11px] text-slate-400">n = {{ $latest?->trades_completed ?? 0 }} forward trades — read deltas with sample size in mind.</p>
        </section>

        {{-- ── Current forward + open position ─────────────── --}}
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_300px]">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex items-center justify-between">
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Forward equity curve</h3>
                    <span class="font-mono text-xs text-slate-500">net ₹{{ number_format((float) ($latest?->net_capital ?? $test->starting_capital)) }}</span>
                </div>
                @if ($equity['hasCurve'])
                    <svg viewBox="0 0 {{ $equity['w'] }} {{ $equity['h'] }}" preserveAspectRatio="none" class="mt-3 h-36 w-full">
                        <line x1="0" y1="{{ $equity['startY'] }}" x2="{{ $equity['w'] }}" y2="{{ $equity['startY'] }}" stroke="#e2e8f0" stroke-width="1" stroke-dasharray="4 4"/>
                        <polyline points="{{ $equity['points'] }}" fill="none" stroke="#4f46e5" stroke-width="2"/>
                    </svg>
                @else
                    <p class="mt-3 text-sm text-slate-400">One snapshot so far — the curve builds as daily snapshots accumulate.</p>
                @endif
            </section>

            <aside class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Open position</h3>
                @if ($latest?->open_position)
                    @php($op = $latest->open_position)
                    <p class="mt-2 text-sm font-semibold text-slate-900">{{ ucfirst($op['direction']) }} @ {{ number_format((float) $op['entryPrice'], 2) }}</p>
                    <p class="mt-0.5 text-xs text-slate-500">held {{ $op['barsHeld'] }} bars · since {{ \Illuminate\Support\Str::of($op['entryAt'])->before(' ') }}</p>
                @else
                    <p class="mt-2 text-sm text-slate-400">Flat — no open position.</p>
                @endif
                <div class="mt-4 border-t border-slate-100 pt-3 text-xs text-slate-500">
                    <div class="flex justify-between"><span>Signals</span><span class="font-mono text-slate-700">{{ $latest?->signals_to_date ?? 0 }}</span></div>
                    <div class="mt-1 flex justify-between"><span>Trades</span><span class="font-mono text-slate-700">{{ $latest?->trades_completed ?? 0 }}</span></div>
                    <div class="mt-1 flex justify-between"><span>Max drawdown</span><span class="font-mono text-slate-700">{{ number_format((float) ($latest?->net_max_drawdown_pct ?? 0), 2) }}%</span></div>
                </div>
            </aside>
        </div>

        {{-- ── Forward trades ──────────────────────────────── --}}
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">Forward trades <span class="text-slate-400">({{ count($tradeRows) }})</span></h3>
                <span class="text-[11px] text-slate-400">click a trade for its chart · points are direction-adjusted</span>
            </div>
            @if (count($tradeRows) === 0)
                <div class="px-5 py-10 text-center text-sm text-slate-400">
                    No completed forward trades yet — they appear here as post-deploy candles trigger the strategy.
                </div>
            @else
                <div class="max-h-96 overflow-auto">
                    <table class="min-w-full divide-y divide-slate-100 text-sm">
                        <thead class="sticky top-0 bg-white">
                            <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                                <th class="px-5 py-2">#</th>
                                <th class="px-3 py-2">Side</th>
                                <th class="px-3 py-2">Entry</th>
                                <th class="px-3 py-2 text-right">Entry px</th>
                                <th class="px-3 py-2">Exit</th>
                                <th class="px-3 py-2 text-right">Exit px</th>
                                <th class="px-3 py-2 text-right">Bars</th>
                                <th class="px-3 py-2 text-right">Points</th>
                                <th class="px-3 py-2 text-right">Cumulative</th>
                                <th class="px-3 py-2">Exit reason</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-50">
                            @foreach ($tradeRows as $i => $r)
                                <tr wire:click="inspect({{ $i }})" class="cursor-pointer hover:bg-primary-50/60">
                                    <td class="px-5 py-2 font-mono text-xs text-slate-400">{{ $i + 1 }}</td>
                                    <td class="px-3 py-2">
                                        <span @class([
                                            'inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium',
                                            'bg-emerald-50 text-emerald-700' => $r['direction'] === 'bull',
                                            'bg-rose-50 text-rose-700' => $r['direction'] === 'bear',
                                        ])>{{ $r['direction'] === 'bull' ? 'Long' : 'Short' }}</span>
                                    </td>
                                    <td class="px-3 py-2 font-mono text-xs text-slate-600">{{ $r['entryAt'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono text-xs text-slate-600 tabular-nums">{{ $r['entryPrice'] }}</td>
                                    <td class="px-3 py-2 font-mono text-xs text-slate-600">{{ $r['exitAt'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono text-xs text-slate-600 tabular-nums">{{ $r['exitPrice'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono text-xs text-slate-500 tabular-nums">{{ $r['bars'] }}</td>
                                    <td @class(['px-3 py-2 text-right font-mono text-xs font-semibold tabular-nums', 'text-emerald-700' => $r['pts'] >= 0, 'text-rose-700' => $r['pts'] < 0])>
                                        {{ $r['pts'] >= 0 ? '+' : '' }}{{ number_format($r['pts'], 2) }}
                                    </td>
                                    <td @class(['px-3 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $r['cumPts'] >= 0, 'text-rose-700' => $r['cumPts'] < 0])>
                                        {{ $r['cumPts'] >= 0 ? '+' : '' }}{{ number_format($r['cumPts'], 2) }}
                                    </td>
                                    <td class="px-3 py-2 text-xs text-slate-500">{{ $r['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        {{-- ── Snapshot ledger ─────────────────────────────── --}}
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">Snapshot ledger <span class="text-slate-400">({{ $snapshots->count() }})</span></h3>
            </div>
            <div class="max-h-80 overflow-auto">
                <table class="min-w-full divide-y divide-slate-100 text-sm">
                    <thead class="sticky top-0 bg-white">
                        <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            <th class="px-5 py-2">Date</th>
                            <th class="px-3 py-2 text-right">Trades</th>
                            <th class="px-3 py-2 text-right">Net capital</th>
                            <th class="px-3 py-2 text-right">Net return</th>
                            <th class="px-3 py-2 text-right">Drawdown</th>
                            <th class="px-3 py-2 text-right">Open</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ($snapshots->sortByDesc('as_of_date') as $s)
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-5 py-2 font-mono text-xs text-slate-600">{{ $s->as_of_date->toDateString() }}</td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-600 tabular-nums">{{ $s->trades_completed }}</td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-600 tabular-nums">₹{{ number_format((float) $s->net_capital) }}</td>
                                <td @class(['px-3 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => (float) $s->net_return_pct >= 0, 'text-rose-700' => (float) $s->net_return_pct < 0])>
                                    {{ (float) $s->net_return_pct >= 0 ? '+' : '' }}{{ number_format((float) $s->net_return_pct, 2) }}%
                                </td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-600 tabular-nums">{{ number_format((float) $s->net_max_drawdown_pct, 2) }}%</td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-500">{{ $s->open_position ? 1 : 0 }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Trade Inspector modal (shared with the backtest, fed a forward trade) --}}
        @if ($inspectOpen && $inspector)
            @include('livewire.lab.partials.trade-inspector', ['v' => $inspector, 'nav' => $inspectorNav])
        @endif
    @endif
</div>
