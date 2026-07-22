<div wire:poll.30s class="space-y-5">
    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Market Cockpit</h1>
            <p class="text-sm text-slate-500">Price, breadth &amp; option PCR for your watch set — refreshes every 30s. Nothing is stored.</p>
        </div>
        <span @class([
            'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold',
            'border border-emerald-200 bg-emerald-50 text-emerald-700' => $connected,
            'border border-amber-200 bg-amber-50 text-amber-700' => ! $connected,
        ])>
            <span @class(['h-1.5 w-1.5 rounded-full', 'bg-emerald-500' => $connected, 'bg-amber-500' => ! $connected])></span>
            {{ $connected ? 'Broker connected' : 'Broker not connected' }}
        </span>
    </div>

    @if ($error)
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700">{{ $error }}</div>
    @endif

    @if (! $connected)
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-8 text-center text-sm text-amber-700">
            Connect your Kotak Neo session to stream live market data.
        </div>
    @endif

    {{-- Instrument cards --}}
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        @foreach ($rows as $row)
            @php($q = $row->quote)
            @php($up = $q && $q->change > 0)
            @php($down = $q && $q->change < 0)
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                {{-- Title + price --}}
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="flex items-center gap-2">
                            {{-- FX rows carry no option chain, so only index/commodity instruments
                                 drill through to the per-instrument cockpit. --}}
                            @if ($row->kind !== 'fx')
                                <a href="{{ route('markets.cockpit', $row->key) }}"
                                   class="group inline-flex items-center gap-1 font-semibold text-slate-900 hover:text-primary-600"
                                   title="Open the {{ $row->label }} cockpit">
                                    {{ $row->label }}
                                    <svg viewBox="0 0 20 20" class="h-3.5 w-3.5 text-slate-300 transition group-hover:translate-x-0.5 group-hover:text-primary-500" fill="none" aria-hidden="true">
                                        <path d="M7 5l5 5-5 5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </a>
                            @else
                                <span class="font-semibold text-slate-900">{{ $row->label }}</span>
                            @endif
                            @if ($row->contractSymbol)
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400" title="{{ $row->contractSymbol }}">fut</span>
                            @endif
                        </div>
                        @if ($row->note)
                            <div class="mt-0.5 text-xs text-slate-400">{{ $row->note }}</div>
                        @endif
                    </div>
                    <div class="text-right">
                        <div class="text-xl font-semibold @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-900 @endif">
                            {{ $q ? $row->pricePrefix.number_format($q->ltp, 2) : '—' }}
                        </div>
                        <div class="text-xs @if($up) text-emerald-600 @elseif($down) text-rose-600 @else text-slate-400 @endif">
                            @if ($q)
                                {{ $q->change > 0 ? '+' : '' }}{{ $row->pricePrefix }}{{ number_format($q->change, 2) }} ({{ number_format($q->pctChange, 2) }}%)
                            @else
                                —
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Advance / decline --}}
                @if ($row->breadth && $row->breadth->hasData())
                    @php($b = $row->breadth)
                    <div class="mt-3">
                        <div class="mb-1 flex items-center justify-between text-xs text-slate-500">
                            <span>Advance / Decline</span>
                            <span><span class="font-semibold text-emerald-600">{{ $b->advances }}</span> / <span class="font-semibold text-rose-600">{{ $b->declines }}</span></span>
                        </div>
                        <div class="flex h-2.5 overflow-hidden rounded-full bg-slate-100">
                            <div class="bg-emerald-500" style="width: {{ $b->advancePct() }}%"></div>
                            <div class="bg-rose-500" style="width: {{ $b->declinePct() }}%"></div>
                        </div>
                    </div>
                @endif

                {{-- Option chain (from latest stored capture) --}}
                @if ($row->chain)
                    @php($c = $row->chain)
                    @php($dec = $row->pricePrefix ? 2 : 0)
                    <div class="mt-3 grid grid-cols-3 gap-2 text-center">
                        <div class="rounded-lg bg-slate-50 px-2 py-1.5">
                            <div class="text-[11px] uppercase tracking-wide text-slate-400">PCR ATM</div>
                            <div class="text-sm font-semibold text-slate-800">{{ $c->pcrAtm ?? '—' }}</div>
                        </div>
                        <div class="rounded-lg bg-slate-50 px-2 py-1.5">
                            <div class="text-[11px] uppercase tracking-wide text-slate-400">PCR ±{{ $c->bandSpan }}</div>
                            <div class="text-sm font-semibold text-slate-800">{{ $c->pcrBand ?? '—' }}</div>
                        </div>
                        <div class="rounded-lg bg-slate-50 px-2 py-1.5">
                            <div class="text-[11px] uppercase tracking-wide text-slate-400">Max pain</div>
                            <div class="text-sm font-semibold text-slate-800">{{ $c->maxPain !== null ? $row->pricePrefix.number_format($c->maxPain, $dec) : '—' }}</div>
                        </div>
                    </div>
                    <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500">
                        @if ($c->expectedLow !== null)
                            <span>Range <span class="font-medium text-slate-700">{{ $row->pricePrefix }}{{ number_format($c->expectedLow, $dec) }}–{{ $row->pricePrefix }}{{ number_format($c->expectedHigh, $dec) }}</span></span>
                        @endif
                        @if ($c->buildup)
                            <span @class([
                                'rounded px-1.5 py-0.5 font-semibold',
                                'bg-emerald-50 text-emerald-700' => str_contains($c->buildup, 'Long buildup') || str_contains($c->buildup, 'Short covering'),
                                'bg-rose-50 text-rose-700' => str_contains($c->buildup, 'Short buildup') || str_contains($c->buildup, 'Long unwinding'),
                                'bg-slate-100 text-slate-500' => $c->buildup === 'Flat',
                            ])>{{ $c->buildup }}</span>
                        @endif
                        @if ($c->supportStrike !== null)
                            <span>Support <span class="font-medium text-emerald-700">{{ $row->pricePrefix }}{{ number_format($c->supportStrike, $dec) }}</span></span>
                        @endif
                        @if ($c->resistanceStrike !== null)
                            <span>Resist <span class="font-medium text-rose-700">{{ $row->pricePrefix }}{{ number_format($c->resistanceStrike, $dec) }}</span></span>
                        @endif
                    </div>
                    <div class="mt-1 text-right text-[11px] text-slate-300">chain as of {{ $c->capturedAt->timezone('Asia/Kolkata')->format('d M H:i') }}</div>
                @endif
            </div>
        @endforeach
    </div>
</div>
