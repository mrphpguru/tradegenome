<div class="space-y-5">

    {{-- Header: what is being tested --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Backtest · {{ $strategy->name }}</h2>
            <p class="mt-0.5 text-sm text-slate-500">
                <span class="font-mono text-xs text-slate-600">{{ strtoupper($strategy->instrument_scope[0] ?? '—') }} · {{ $granularity }}</span>
                @php
                    $c = $strategy->metadata_json['claim'] ?? null;
                    $isWinRateClaim = is_array($c) && ($c['metric'] ?? null) === 'win_rate';
                @endphp
                @if ($isWinRateClaim)
                    <span class="text-slate-300">|</span> Testing claim:
                    <span class="font-medium text-slate-700">{{ $c['min'] ?? '' }}–{{ $c['max'] ?? '' }}% win rate</span>
                @endif
            </p>
        </div>
    </div>

    {{-- ── Configuration ─────────────────────────────────── --}}
    <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Configuration</h3>
        <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
            <label class="block">
                <span class="text-xs font-medium text-slate-500">From</span>
                <input type="date" wire:model="from" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">To</span>
                <input type="date" wire:model="to" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">Granularity</span>
                <select wire:model="granularity" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
                    @foreach (['m1','m2','m3','m4','m5','m10','m15','m30','h1','d1'] as $g)
                        <option value="{{ $g }}">{{ $g }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">Initial capital (₹)</span>
                <input type="number" wire:model="capital" min="0" step="1000" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
        </div>

        <h3 class="mt-4 text-[11px] font-semibold uppercase tracking-wide text-slate-400">Cost model</h3>
        <div class="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-4">
            <label class="block">
                <span class="text-xs font-medium text-slate-500">Brokerage / order (₹)</span>
                <input type="number" wire:model="brokerage" min="0" step="1" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">Exchange (bps)</span>
                <input type="number" wire:model="exchangeBps" min="0" step="0.1" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">STT (bps)</span>
                <input type="number" wire:model="sttBps" min="0" step="0.05" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-slate-500">Slippage (bps/side)</span>
                <input type="number" wire:model="slippageBps" min="0" step="0.1" class="mt-1 block w-full rounded-lg border-slate-200 text-sm focus:border-primary-500 focus:ring-primary-500/30">
            </label>
        </div>

        <div class="mt-4 flex items-center gap-3">
            <button type="button" wire:click="run" wire:loading.attr="disabled"
                class="inline-flex items-center gap-2 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:opacity-60">
                <svg wire:loading.remove wire:target="run" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M6.3 2.8A1 1 0 004.8 3.7v12.6a1 1 0 001.5.86l10.5-6.3a1 1 0 000-1.72L6.3 2.8z"/></svg>
                <svg wire:loading wire:target="run" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"/></svg>
                <span wire:loading.remove wire:target="run">{{ $savedInfo ? 'Re-run Backtest' : 'Run Backtest' }}</span>
                <span wire:loading wire:target="run">Running…</span>
            </button>
            @if ($savedInfo && ! $savedInfo['stale'])
                <span class="inline-flex items-center gap-1.5 text-xs text-slate-400">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 text-emerald-500"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 011.4-1.4l3.1 3.1 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                    Saved backtest · ran {{ $savedInfo['at'] }} — no re-run needed unless criteria change.
                </span>
            @else
                <span class="text-xs text-slate-400">Gross of nothing — costs applied per the model above.</span>
            @endif
        </div>
    </section>

    {{-- Criteria changed since the saved run --}}
    @if ($savedInfo && $savedInfo['stale'])
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-800">
            <span class="font-semibold">Criteria changed</span>
            <span>Showing your last saved backtest from {{ $savedInfo['at'] }} — {{ $savedInfo['reason'] }}. Re-run to update it.</span>
        </div>
    @endif

    {{-- ── Results ───────────────────────────────────────── --}}
    @if ($error)
        <div class="rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm text-amber-800">{{ $error }}</div>
    @elseif (! $hasRun)
        <div class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-12 text-center text-sm text-slate-400">
            Configure the window and costs, then <span class="font-medium text-slate-600">Run Backtest</span> to see results.
        </div>
    @elseif ($result)
        @php($s = $result->summary)

        {{-- Claim vs Actual banner --}}
        @if ($claim)
            <div @class([
                'flex flex-wrap items-center gap-x-6 gap-y-2 rounded-2xl border px-5 py-4',
                'border-rose-200 bg-rose-50' => ! $claim['supported'],
                'border-emerald-200 bg-emerald-50' => $claim['supported'],
            ])>
                <div>
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Claim</span>
                    <p class="text-sm font-semibold text-slate-800">{{ $claim['min'] }}–{{ $claim['max'] }}% win rate</p>
                </div>
                <div>
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Actual</span>
                    <p class="text-sm font-semibold text-slate-800">{{ number_format($claim['actual'], 1) }}%</p>
                </div>
                <div class="ml-auto">
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Verdict</span>
                    <p @class(['text-sm font-bold', 'text-rose-700' => ! $claim['supported'], 'text-emerald-700' => $claim['supported']])>
                        {{ $claim['supported'] ? 'Supported' : 'Not Supported' }}
                    </p>
                </div>
            </div>
        @endif

        {{-- Metric cards --}}
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-3 xl:grid-cols-6">
            @foreach ($metrics as $card)
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $card['label'] }}</div>
                    <div @class([
                        'mt-1.5 font-mono text-2xl font-semibold tabular-nums',
                        'text-emerald-700' => $card['tone'] === 'emerald',
                        'text-rose-700' => $card['tone'] === 'rose',
                        'text-slate-900' => $card['tone'] === 'slate',
                    ])>{{ $card['value'] }}</div>
                </div>
            @endforeach
        </div>

        {{-- Position plan --}}
        @if ($positionCard)
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Position plan</h3>
                <div class="mt-2 flex flex-wrap gap-x-8 gap-y-2 text-sm">
                    <div><span class="text-slate-400">Entry</span> <span class="font-semibold text-slate-800">{{ $positionCard['entry'] }}</span></div>
                    @if ($positionCard['partial'])
                        <div><span class="text-slate-400">Partial</span> <span class="font-semibold text-slate-800">{{ $positionCard['partial'] }}</span></div>
                    @endif
                    <div><span class="text-slate-400">Runner</span> <span class="font-semibold text-slate-800">{{ $positionCard['runner'] }}</span></div>
                </div>
            </section>
        @endif

        {{-- Capital curve --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between">
                <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Capital curve</h3>
                <div class="flex items-center gap-3 text-[11px] text-slate-500">
                    <span class="inline-flex items-center gap-1"><span class="h-0.5 w-4 bg-primary-500"></span>Net</span>
                    <span class="inline-flex items-center gap-1"><span class="h-0.5 w-4 bg-slate-300"></span>Gross</span>
                </div>
            </div>
            <svg viewBox="0 0 {{ $chart['w'] }} {{ $chart['h'] }}" preserveAspectRatio="none" class="mt-3 h-44 w-full">
                <line x1="0" y1="{{ $chart['startY'] }}" x2="{{ $chart['w'] }}" y2="{{ $chart['startY'] }}" stroke="#e2e8f0" stroke-width="1" stroke-dasharray="4 4"/>
                <polyline points="{{ $chart['grossPts'] }}" fill="none" stroke="#cbd5e1" stroke-width="1.5"/>
                <polyline points="{{ $chart['netPts'] }}" fill="none" stroke="#4f46e5" stroke-width="2"/>
            </svg>
            <div class="mt-1 flex justify-between font-mono text-[11px] text-slate-400">
                <span>₹{{ number_format($chart['start']) }} start</span>
                <span>net ₹{{ number_format($chart['netFinal']) }}</span>
            </div>
        </section>

        {{-- Trade table --}}
        <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">Trades <span class="text-slate-400">({{ count($filtered) }} of {{ number_format($s->tradeCount) }})</span></h3>
                <div class="flex flex-wrap gap-1">
                    @foreach (['all' => 'All', 'winners' => 'Winners', 'losers' => 'Losers', 'lt5' => '<5 bars', 'gt20' => '>20 bars', 'best10' => 'Best 10', 'worst10' => 'Worst 10'] as $key => $label)
                        <button type="button" wire:click="setFilter('{{ $key }}')" @class([
                            'rounded-full px-2.5 py-1 text-[11px] font-medium transition',
                            'bg-primary-600 text-white' => $filter === $key,
                            'bg-slate-100 text-slate-600 hover:bg-slate-200' => $filter !== $key,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
            </div>
            <p class="px-5 pt-2 text-[11px] text-slate-400">Click any trade to open the Trade Inspector.</p>
            <div class="max-h-96 overflow-auto">
                <table class="min-w-full divide-y divide-slate-100 text-sm">
                    <thead class="sticky top-0 bg-white">
                        <tr class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                            <th class="px-5 py-2">Dir</th>
                            <th class="px-3 py-2">Entry</th>
                            <th class="px-3 py-2 text-right">In</th>
                            <th class="px-3 py-2">Exit</th>
                            <th class="px-3 py-2 text-right">Out</th>
                            <th class="px-3 py-2 text-right">Return %</th>
                            <th class="px-3 py-2 text-right">P&amp;L (pts)</th>
                            <th class="px-3 py-2 text-right">Bars</th>
                            <th class="px-3 py-2">Reason</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ($tradeRows as $row)
                            <tr wire:click="inspect({{ $row['pos'] }})" class="cursor-pointer hover:bg-primary-50/60">
                                <td class="px-5 py-2 text-slate-600">{{ $row['o']->direction->label() }}</td>
                                <td class="px-3 py-2 font-mono text-xs text-slate-500">{{ $row['o']->entryAt->format('m-d H:i') }}</td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-600">{{ number_format($row['o']->entryPrice, 2) }}</td>
                                <td class="px-3 py-2 font-mono text-xs text-slate-500">{{ $row['o']->exitAt->format('m-d H:i') }}</td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-600">{{ number_format($row['o']->exitPrice, 2) }}</td>
                                <td @class(['px-3 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $row['o']->returnPct > 0, 'text-rose-700' => $row['o']->returnPct < 0, 'text-slate-500' => $row['o']->returnPct == 0])>
                                    {{ $row['o']->returnPct > 0 ? '+' : '' }}{{ number_format($row['o']->returnPct, 3) }}
                                </td>
                                <td @class(['px-3 py-2 text-right font-mono text-xs tabular-nums font-semibold', 'text-emerald-700' => $row['pnl'] > 0, 'text-rose-700' => $row['pnl'] < 0, 'text-slate-500' => $row['pnl'] == 0])>
                                    {{ $row['pnl'] > 0 ? '+' : '' }}{{ number_format($row['pnl'], 2) }}
                                </td>
                                <td class="px-3 py-2 text-right font-mono text-xs text-slate-500">{{ $row['o']->holdingBars }}</td>
                                <td class="px-3 py-2 text-xs text-slate-500">{{ $row['o']->exitReason->label() }}</td>
                            </tr>
                            @foreach ($row['legs'] as $leg)
                                <tr class="bg-slate-50/50 text-[11px]">
                                    <td class="px-5 py-1 pl-9 text-slate-400">↳ {{ $leg['qty'] }}</td>
                                    <td class="px-3 py-1"></td>
                                    <td class="px-3 py-1"></td>
                                    <td class="px-3 py-1 font-mono text-slate-400">{{ $leg['exitAt'] }}</td>
                                    <td class="px-3 py-1 text-right font-mono text-slate-500">{{ $leg['exitPrice'] }}</td>
                                    <td class="px-3 py-1"></td>
                                    <td class="px-3 py-1 text-right font-mono text-slate-400">{{ $leg['pnl'] }}</td>
                                    <td class="px-3 py-1"></td>
                                    <td class="px-3 py-1 text-slate-400">{{ $leg['reason'] }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                    @if ($footer)
                        <tfoot class="border-t-2 border-slate-200 bg-slate-50">
                            <tr class="font-semibold text-slate-700">
                                <td colspan="6" class="px-5 py-2 text-xs">Totals · {{ $footer['trades'] }} trades · {{ $footer['wins'] }}W / {{ $footer['losses'] }}L</td>
                                <td @class(['px-3 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $footer['totalPts'] > 0, 'text-rose-700' => $footer['totalPts'] < 0, 'text-slate-500' => $footer['totalPts'] == 0])>
                                    {{ $footer['totalPts'] > 0 ? '+' : '' }}{{ number_format($footer['totalPts'], 2) }}
                                </td>
                                <td colspan="2" @class(['px-3 py-2 text-right font-mono text-xs tabular-nums', 'text-emerald-700' => $footer['netRs'] > 0, 'text-rose-700' => $footer['netRs'] < 0, 'text-slate-500' => $footer['netRs'] == 0])>
                                    Net ₹{{ number_format($footer['netRs'], 0) }}
                                </td>
                            </tr>
                            <tr class="text-[11px] text-slate-500">
                                <td colspan="6" class="px-5 pb-2"></td>
                                <td class="px-3 pb-2"></td>
                                <td colspan="2" class="px-3 pb-2 text-right font-mono">Gross ₹{{ number_format($footer['grossRs'], 0) }} · Costs ₹{{ number_format($footer['costsRs'], 0) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </section>
    @endif

    {{-- Trade Inspector modal (TI-1) --}}
    @if ($inspectOpen && $inspector)
        @include('livewire.lab.partials.trade-inspector', ['v' => $inspector, 'nav' => $inspectorNav])
    @endif
</div>
