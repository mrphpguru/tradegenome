<div wire:poll.30s class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Feed Status</h1>
            <p class="text-sm text-slate-500">Broker / provider connectivity — refreshes every 30s. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <span @class([
            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
            'border border-emerald-200 bg-emerald-50 text-emerald-700' => $healthy,
            'border border-rose-200 bg-rose-50 text-rose-700' => ! $healthy,
        ])>
            <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $healthy, 'bg-rose-500' => ! $healthy])></span>
            {{ $healthy ? 'Feeds healthy' : 'Attention needed' }}
        </span>
    </div>

    @if ($flash)
        <div @class([
            'rounded-lg border px-4 py-2.5 text-sm',
            'border-emerald-200 bg-emerald-50 text-emerald-700' => $flashOk,
            'border-rose-200 bg-rose-50 text-rose-700' => ! $flashOk,
        ])>{{ $flash }}</div>
    @endif

    <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
        @foreach ($providers as $p)
            <div @class([
                'rounded-xl border bg-white p-4',
                'border-rose-200 ring-1 ring-rose-100' => $p['status'] === 'down',
                'border-slate-200' => $p['status'] !== 'down',
            ])>
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="font-semibold text-slate-900">{{ $p['label'] }}</div>
                        <div class="mt-0.5 text-xs text-slate-400">{{ $p['role'] }}</div>
                    </div>
                    <span @class([
                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold',
                        'bg-emerald-50 text-emerald-700' => $p['status'] === 'ok',
                        'bg-rose-50 text-rose-700' => $p['status'] === 'down',
                        'bg-slate-100 text-slate-500' => $p['status'] === 'info',
                    ])>
                        <span @class([
                            'h-1.5 w-1.5 rounded-full',
                            'bg-emerald-500 animate-pulse' => $p['status'] === 'ok',
                            'bg-rose-500' => $p['status'] === 'down',
                            'bg-slate-400' => $p['status'] === 'info',
                        ])></span>
                        {{ $p['connected'] ? 'Connected' : ($p['status'] === 'down' ? 'Down' : 'No session') }}
                    </span>
                </div>

                <div class="mt-3 text-sm text-slate-600">{{ $p['detail'] }}</div>
                @if ($p['since'])
                    <div class="mt-1 text-xs text-slate-400">Since {{ $p['since'] }}</div>
                @endif

                <div class="mt-3">
                    <button type="button" wire:click="{{ $p['action'] }}" wire:loading.attr="disabled" wire:target="{{ $p['action'] }}"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-60">
                        <span wire:loading.remove wire:target="{{ $p['action'] }}">{{ $p['actionLabel'] }}</span>
                        <span wire:loading wire:target="{{ $p['action'] }}">Working…</span>
                    </button>
                </div>
            </div>
        @endforeach
    </div>

    <p class="text-[11px] text-slate-400">Kotak Neo is the live capture feed (sidecar-held session). SmartAPI here is the persisted execution-feed session — candle sync self-authenticates per run, so “No session” isn’t a candle outage (see the Candle Monitor).</p>
</div>
