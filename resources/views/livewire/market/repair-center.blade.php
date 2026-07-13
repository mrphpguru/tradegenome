<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Repair Center</h1>
            <p class="text-sm text-slate-500">Detect and fill missing market-data sessions. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <div class="flex items-center gap-2">
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $openCount === 0,
                'border border-amber-200 bg-amber-50 text-amber-700' => $openCount > 0,
            ])>{{ $openCount }} open {{ \Illuminate\Support\Str::plural('gap', $openCount) }}</span>
            <button type="button" wire:click="gapScan" wire:loading.attr="disabled" wire:target="gapScan"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-60">
                <span wire:loading.remove wire:target="gapScan">Scan</span>
                <span wire:loading wire:target="gapScan">Scanning…</span>
            </button>
            <button type="button" wire:click="gapRepair" wire:loading.attr="disabled" wire:target="gapRepair"
                @disabled($openCount === 0)
                @class([
                    'inline-flex items-center gap-1.5 rounded-lg px-3 py-1 text-xs font-semibold text-white shadow-sm',
                    'bg-primary-600 hover:bg-primary-700' => $openCount > 0,
                    'bg-slate-300 cursor-not-allowed' => $openCount === 0,
                ])>
                <span wire:loading.remove wire:target="gapRepair">Repair up to 25</span>
                <span wire:loading wire:target="gapRepair">Repairing…</span>
            </button>
        </div>
    </div>

    @if ($flash)
        <div @class([
            'rounded-lg border px-4 py-2.5 text-sm',
            'border-emerald-200 bg-emerald-50 text-emerald-700' => $flashOk,
            'border-rose-200 bg-rose-50 text-rose-700' => ! $flashOk,
        ])>{{ $flash }}</div>
    @endif

    @if ($gaps->isEmpty())
        <div class="rounded-xl border border-dashed border-slate-200 bg-white px-4 py-10 text-center">
            <div class="text-sm font-medium text-slate-600">No open gaps</div>
            <p class="mx-auto mt-1 max-w-md text-xs text-slate-400">The warehouse has no missing sessions recorded. Run <span class="font-mono">Scan</span> to re-check the watch set against the trading calendar.</p>
        </div>
    @else
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-[11px] uppercase tracking-wide text-slate-400">
                        <th class="px-4 py-2.5 font-medium">Instrument</th>
                        <th class="px-4 py-2.5 font-medium">TF</th>
                        <th class="px-4 py-2.5 font-medium">Provider</th>
                        <th class="px-4 py-2.5 font-medium">Date</th>
                        <th class="px-4 py-2.5 font-medium text-right">Bars</th>
                        <th class="px-4 py-2.5 font-medium text-right">Tries</th>
                        <th class="px-4 py-2.5 font-medium text-right">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($gaps as $g)
                        <tr class="border-b border-slate-50 last:border-0">
                            <td class="px-4 py-2.5 font-medium text-slate-800">{{ $g['instrument'] }}</td>
                            <td class="px-4 py-2.5 text-slate-500">{{ $g['timeframe'] }}</td>
                            <td class="px-4 py-2.5 text-slate-500">{{ $g['provider'] }}</td>
                            <td class="px-4 py-2.5 text-slate-700">{{ $g['date'] }}</td>
                            <td class="px-4 py-2.5 text-right tabular-nums text-slate-600">{{ $g['actual'] ?? 0 }}/{{ $g['expected'] ?? '?' }}</td>
                            <td class="px-4 py-2.5 text-right tabular-nums text-slate-500">{{ $g['attempts'] }}</td>
                            <td class="px-4 py-2.5 text-right">
                                <span @class([
                                    'inline-flex rounded-full px-2 py-0.5 text-xs font-semibold',
                                    'bg-amber-50 text-amber-700' => $g['status'] === 'open',
                                    'bg-sky-50 text-sky-700' => $g['status'] === 'repairing',
                                ])>{{ ucfirst($g['status']) }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <p class="text-[11px] text-slate-400">Gaps are detected by <span class="font-mono">market:gap-scan</span> against the watch set; repair re-fetches from the provider (bounded to 25 per run). Unfillable gaps (source has no data) are marked and drop off this list.</p>
</div>
