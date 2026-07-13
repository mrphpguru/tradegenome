<div wire:poll.30s class="space-y-5">
    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Candle Capture Monitor</h1>
            <p class="text-sm text-slate-500">Near-live 1-min candle sync (<code class="font-mono text-xs">candles:sync-live</code> → <code class="font-mono text-xs">market_candles</code>) — refreshes every 30s. As of {{ $asOf->format('d M H:i') }} IST.</p>
        </div>
        <div class="flex items-center gap-2">
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
                'border border-emerald-200 bg-emerald-50 text-emerald-700' => $healthy,
                'border border-amber-200 bg-amber-50 text-amber-700' => ! $healthy,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $healthy, 'bg-amber-500' => ! $healthy])></span>
                {{ $healthy ? 'All healthy' : 'Attention needed' }}
            </span>
            <button type="button" wire:click="syncNow" wire:loading.attr="disabled" wire:target="syncNow"
                class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-3 py-1 text-xs font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-60">
                <span wire:loading.remove wire:target="syncNow">Sync now</span>
                <span wire:loading wire:target="syncNow">Syncing…</span>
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

    {{-- Store summary — unified stat bar --}}
    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6">
            @php
                $summaryTiles = [
                    ['label' => 'm1 rows',      'value' => number_format($summary['m1Rows'])],
                    ['label' => 'Total rows',   'value' => number_format($summary['totalRows'])],
                    ['label' => 'Instruments',  'value' => $summary['instruments']],
                    ['label' => 'Retention',    'value' => $summary['retentionDays'].' '.\Illuminate\Support\Str::plural('day', $summary['retentionDays'])],
                    ['label' => 'Earliest bar', 'value' => $summary['earliest']?->format('d M') ?? '—'],
                    ['label' => 'Latest bar',   'value' => $summary['latest']?->format('d M H:i') ?? '—'],
                ];
            @endphp
            @foreach ($summaryTiles as $t)
                <div class="border-b border-slate-100 px-4 py-3 last:border-b-0 lg:border-b-0 lg:border-l lg:first:border-l-0">
                    <div class="text-[10px] font-medium uppercase tracking-wider text-slate-400">{{ $t['label'] }}</div>
                    <div class="mt-1 text-lg font-semibold text-slate-900 tabular-nums">{{ $t['value'] }}</div>
                </div>
            @endforeach
        </div>
        <div class="border-t border-slate-100 bg-slate-50/60 px-4 py-2 text-[11px] text-slate-400">
            Source: <span class="font-medium text-slate-500">{{ implode(', ', $summary['sources']) ?: '—' }}</span>
            @if ($summary['missingIdentity'] > 0)
                <span class="text-amber-600">· {{ number_format($summary['missingIdentity']) }} rows without canonical <code class="font-mono">instrument_id</code></span>
            @endif
        </div>
    </div>

    {{-- Per-instrument monitoring tiles --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($rows as $r)
            @php
                $pct = $r['coverage'] !== null ? (int) round($r['coverage'] * 100) : null;
                $accent = match ($r['status']) {
                    'stale' => 'bg-rose-500',
                    'gap' => 'bg-amber-500',
                    'live' => 'bg-emerald-500',
                    default => 'bg-slate-300',
                };
                $barColor = $pct === null ? 'bg-slate-300'
                    : ($pct >= 98 ? 'bg-emerald-500' : ($pct >= 90 ? 'bg-amber-500' : 'bg-rose-500'));
                $pctColor = $pct === null ? 'text-slate-400'
                    : ($pct >= 98 ? 'text-emerald-600' : ($pct >= 90 ? 'text-amber-600' : 'text-rose-600'));
            @endphp
            <div @class([
                'group relative overflow-hidden rounded-2xl border bg-white shadow-sm transition hover:shadow-md',
                'border-rose-200' => $r['stale'],
                'border-amber-200' => $r['gappy'] && ! $r['stale'],
                'border-slate-200' => ! $r['stale'] && ! $r['gappy'],
            ])>
                <span class="absolute inset-y-0 left-0 w-1 {{ $accent }}"></span>
                <div class="p-5">
                    {{-- Header --}}
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <span @class(['mt-0.5 h-2.5 w-2.5 shrink-0 rounded-full', $accent, 'animate-pulse' => $r['status'] === 'live'])></span>
                            <div>
                                <div class="text-base font-semibold leading-tight text-slate-900">{{ $r['name'] }}</div>
                                <div class="mt-0.5 text-[11px] font-medium uppercase tracking-wide text-slate-400">{{ strtoupper($r['session']) }} · {{ $r['open'] ? 'Open' : 'Closed' }}</div>
                            </div>
                        </div>
                        @php
                            $badge = match (true) {
                                $r['stale'] => ['Stale', 'bg-rose-50 text-rose-700'],
                                $r['status'] === 'gap' => ['Gap', 'bg-amber-50 text-amber-700'],
                                $r['open'] => ['Live', 'bg-emerald-50 text-emerald-700'],
                                default => ['Idle', 'bg-slate-100 text-slate-500'],
                            };
                        @endphp
                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $badge[1] }}">{{ $badge[0] }}</span>
                    </div>

                    {{-- Focal: coverage --}}
                    @if ($pct !== null)
                        <div class="mt-4">
                            <div class="flex items-baseline justify-between">
                                <span class="text-[11px] font-medium uppercase tracking-wide text-slate-400">Coverage today</span>
                                <span class="text-2xl font-semibold tabular-nums leading-none {{ $pctColor }}">{{ $pct }}<span class="text-sm font-medium text-slate-400">%</span></span>
                            </div>
                            <div class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full {{ $barColor }} transition-all duration-500" style="width: {{ max(3, $pct) }}%"></div>
                            </div>
                            <div class="mt-1.5 text-[11px] text-slate-400">
                                <span class="font-medium text-slate-500 tabular-nums">{{ number_format($r['todayBars']) }} / {{ number_format($r['expected']) }}</span> bars
                                @if ($r['missing'])<span class="text-amber-600">· {{ $r['missing'] }} missing</span>@endif
                            </div>
                        </div>
                    @else
                        <div class="mt-4 rounded-xl bg-slate-50 px-3 py-4 text-center">
                            <div class="text-sm font-medium text-slate-500">Outside market hours</div>
                            <div class="mt-0.5 text-[11px] text-slate-400">No coverage expected right now</div>
                        </div>
                    @endif

                    {{-- Footer metrics --}}
                    <div class="mt-4 grid grid-cols-3 divide-x divide-slate-100 border-t border-slate-100 pt-3 text-center">
                        <div class="px-1">
                            <div class="text-[10px] uppercase tracking-wider text-slate-400">Last bar</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-800 tabular-nums">{{ $r['lastAt']?->format('H:i') ?? '—' }}</div>
                            <div @class(['text-[10px]', 'text-rose-500' => $r['stale'], 'text-slate-400' => ! $r['stale']])>{{ $r['age'] !== null ? $r['age'].'m ago' : 'never' }}</div>
                        </div>
                        <div class="px-1">
                            <div class="text-[10px] uppercase tracking-wider text-slate-400">Bars today</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-800 tabular-nums">{{ number_format($r['todayBars']) }}</div>
                            <div class="text-[10px] text-slate-400">1-min</div>
                        </div>
                        <div class="px-1">
                            <div class="text-[10px] uppercase tracking-wider text-slate-400">History</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-800 tabular-nums">{{ $r['retentionDays'] }}</div>
                            <div class="text-[10px] text-slate-400">{{ \Illuminate\Support\Str::plural('session', $r['retentionDays']) }}</div>
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <p class="text-[11px] text-slate-400">
        Stale = market open with no bar in the last {{ \App\Domain\MarketData\Services\CandleHealth::STALE_MINUTES }} min.
        Gap = more than {{ \App\Domain\MarketData\Services\CandleHealth::GAP_TOLERANCE }} minute-bars missing vs the session elapsed so far.
        Idle outside market hours is normal. Bars = today actual/expected; Days = distinct sessions of m1 history stored.
    </p>
</div>
