<div wire:poll.30s class="space-y-5">
    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Capture Health</h1>
            <p class="text-sm text-slate-500">Live option-chain capture monitor — refreshes every 30s. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <div class="flex items-center gap-2">
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $connected,
                'border border-rose-200 bg-rose-50 text-rose-700' => ! $connected,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $connected, 'bg-rose-500' => ! $connected])></span>
                Broker {{ $connected ? 'connected' : 'disconnected' }}
            </span>
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $healthy,
                'border border-amber-200 bg-amber-50 text-amber-700' => ! $healthy,
            ])>{{ $healthy ? 'All healthy' : 'Attention needed' }}</span>

            <button type="button" wire:click="reconnect" wire:loading.attr="disabled" wire:target="reconnect"
                class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-60">
                <span wire:loading.remove wire:target="reconnect">Reconnect broker</span>
                <span wire:loading wire:target="reconnect">Connecting…</span>
            </button>
            <button type="button" wire:click="captureNow" wire:loading.attr="disabled" wire:target="captureNow"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-60">
                <span wire:loading.remove wire:target="captureNow">Capture now</span>
                <span wire:loading wire:target="captureNow">Capturing…</span>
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

    @unless ($connected)
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700">
            No live broker session — captures will fail until it's restored. Click <strong>Reconnect broker</strong> above
            (hands-off when <code class="font-mono">KOTAK_TOTP_SECRET</code> is set), or run <code class="font-mono">kotak:connect</code> on the host.
        </div>
    @endunless

    {{-- Per-underlying cards --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($rows as $r)
            <div @class([
                'rounded-xl border bg-white p-4',
                'border-rose-200 ring-1 ring-rose-100' => $r['stale'],
                'border-slate-200' => ! $r['stale'],
            ])>
                <div class="flex items-center justify-between">
                    <div class="font-semibold text-slate-900">{{ $r['name'] }}</div>
                    @if ($r['stale'])
                        <span class="inline-flex items-center gap-1 rounded-full bg-rose-50 px-2 py-0.5 text-xs font-semibold text-rose-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span> Stale
                        </span>
                    @elseif ($r['open'])
                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">
                            <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-500"></span> Live
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-500">Idle</span>
                    @endif
                </div>
                <div class="mt-0.5 text-xs text-slate-400">{{ $r['segment'] }} · market {{ $r['open'] ? 'open' : 'closed' }}</div>

                <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                    <div>
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">Last</div>
                        <div class="text-sm font-medium text-slate-800">{{ $r['lastAt']?->format('H:i') ?? '—' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">Age</div>
                        <div @class(['text-sm font-medium', 'text-rose-600' => $r['stale'], 'text-slate-800' => ! $r['stale']])>{{ $r['age'] !== null ? $r['age'].'m' : 'never' }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">Strikes</div>
                        <div class="text-sm font-medium text-slate-800">{{ $r['strikes'] ?: '—' }}</div>
                    </div>
                </div>

                <div class="mt-2 text-right text-[11px]">
                    <span @class([
                        'rounded px-1.5 py-0.5 font-semibold',
                        'bg-emerald-50 text-emerald-700' => $r['status'] === 'ok',
                        'bg-amber-50 text-amber-700' => $r['status'] === 'partial',
                        'bg-rose-50 text-rose-700' => $r['status'] === 'failed',
                        'bg-slate-100 text-slate-400' => ! $r['status'],
                    ])>{{ $r['status'] ?? 'no capture yet' }}</span>
                </div>
            </div>
        @endforeach
    </div>

    <p class="text-[11px] text-slate-400">Stale = market open with no capture in the last {{ \App\Domain\MarketData\Services\CaptureHealth::STALE_MINUTES }} min (two missed 5-min cycles). Idle outside market hours is normal.</p>
</div>
