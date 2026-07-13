<div wire:poll.60s class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Data Quality</h1>
            <p class="text-sm text-slate-500">Integrity of the market-data warehouse. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <div class="flex items-center gap-2">
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $healthy,
                'border border-amber-200 bg-amber-50 text-amber-700' => ! $healthy,
            ])>{{ $healthy ? 'No issues' : 'Issues found' }}</span>
            <button type="button" wire:click="gapScan" wire:loading.attr="disabled" wire:target="gapScan"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-60">
                <span wire:loading.remove wire:target="gapScan">Run gap scan</span>
                <span wire:loading wire:target="gapScan">Scanning…</span>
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

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        @foreach ($checks as $c)
            <div @class([
                'rounded-xl border bg-white p-4',
                'border-amber-200 ring-1 ring-amber-100' => $c['status'] === 'warn',
                'border-slate-200' => $c['status'] !== 'warn',
            ])>
                <div class="flex items-center justify-between gap-3">
                    <span class="text-sm font-medium text-slate-700">{{ $c['label'] }}</span>
                    <span @class([
                        'inline-flex h-5 w-5 items-center justify-center rounded-full text-[11px] font-bold',
                        'bg-emerald-100 text-emerald-700' => $c['status'] === 'ok',
                        'bg-amber-100 text-amber-700' => $c['status'] === 'warn',
                        'bg-slate-100 text-slate-500' => $c['status'] === 'info',
                    ])>{{ $c['status'] === 'ok' ? '✓' : ($c['status'] === 'warn' ? '!' : 'i') }}</span>
                </div>
                <div class="mt-2 text-lg font-semibold text-slate-900 tabular-nums">{{ $c['value'] }}</div>
                <div class="mt-0.5 text-xs text-slate-400">{{ $c['hint'] }}</div>
            </div>
        @endforeach
    </div>
</div>
