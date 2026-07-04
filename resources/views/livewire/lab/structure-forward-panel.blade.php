<div class="space-y-4">
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">Forward Test <span class="text-slate-400">· Price Structure (paper, fact engine)</span></h2>
                <p class="text-xs text-slate-500">{{ $symbol }} {{ $timeframe }} · <span class="font-medium">{{ number_format($factCount) }}</span> facts · bars fed one at a time (T = each newly closed bar). Same decisions as Backtest — guaranteed by the parity test.</p>
            </div>
            <div class="flex items-center gap-2">
                <label class="text-xs text-slate-500">bars
                    <select wire:model="recent" class="ml-1 rounded-md border-slate-300 text-xs">
                        @foreach ([1000, 2000, 3000, 5000] as $n)<option value="{{ $n }}">{{ number_format($n) }}</option>@endforeach
                    </select>
                </label>
                <button wire:click="run" wire:loading.attr="disabled" wire:target="run"
                    class="inline-flex items-center gap-1.5 rounded-md bg-primary-600 px-3 py-2 text-xs font-semibold text-white hover:bg-primary-700 disabled:opacity-60">
                    <span wire:loading.remove wire:target="run">Run forward test</span>
                    <span wire:loading wire:target="run">Running…</span>
                </button>
            </div>
        </div>
        @if ($error)<p class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">{{ $error }}</p>@endif
    </div>

    @if ($result)
        @php $s = $result['stats']; @endphp
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
            @foreach ([['Executions', $s['trades']], ['Win rate', $s['win_rate'].'%'], ['Net R', $s['net_r']], ['Avg R', $s['avg_r']], ['Profit factor', $s['profit_factor']]] as [$label, $value])
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}</p>
                    <p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ $value }}</p>
                </div>
            @endforeach
        </div>

        @if ($result['open'])
            <div class="rounded-2xl border border-sky-200 bg-sky-50/50 p-4 text-sm text-sky-900">
                <span class="font-semibold">Open position</span> — entered bar {{ $result['open']['entryIndex'] }} @ {{ round($result['open']['entry'], 2) }} · stop {{ round($result['open']['stop'], 2) }} · target {{ round($result['open']['target'], 2) }} (still live at the newest bar).
            </div>
        @endif

        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="border-b border-slate-100 px-4 py-2 text-sm font-semibold text-slate-900">Simulated executions <span class="text-slate-400">· {{ count($result['executions']) }}</span></div>
            <div class="max-h-96 overflow-auto">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 bg-slate-50 text-[11px] uppercase tracking-wide text-slate-400">
                        <tr><th class="px-3 py-2 text-left">#</th><th class="px-3 py-2 text-right">Entry bar</th><th class="px-3 py-2 text-right">Exit bar</th><th class="px-3 py-2 text-right">Entry</th><th class="px-3 py-2 text-right">Exit</th><th class="px-3 py-2 text-right">R</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($result['executions'] as $i => $t)
                            <tr class="{{ $t['win'] ? 'bg-emerald-50/30' : 'bg-rose-50/30' }}">
                                <td class="px-3 py-1.5 text-slate-400">{{ $i + 1 }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums text-xs text-slate-500">{{ $t['entry_index'] }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums text-xs text-slate-500">{{ $t['exit_index'] }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums">{{ $t['entry'] }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums">{{ $t['exit'] }}</td>
                                <td class="px-3 py-1.5 text-right tabular-nums font-semibold {{ $t['win'] ? 'text-emerald-600' : 'text-rose-600' }}">{{ $t['r'] > 0 ? '+' : '' }}{{ $t['r'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @elseif (! $error)
        <p class="rounded-2xl border border-dashed border-slate-200 bg-slate-50 p-8 text-center text-sm text-slate-400">Run the forward test — bars replay one at a time as if closing live.</p>
    @endif
</div>
