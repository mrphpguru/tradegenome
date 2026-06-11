<div class="space-y-5">
    {{-- Header + controls --}}
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Option History</h1>
            <p class="text-sm text-slate-500">PCR &amp; max-pain across expiry cycles — end-of-day, from the option-chain archive.</p>
        </div>
        <div class="flex items-center gap-2">
            @foreach (['1M', '3M', '6M', '1Y'] as $r)
                <button wire:click="setRange('{{ $r }}')" @class([
                    'rounded-lg px-3 py-1.5 text-sm font-medium transition',
                    'bg-slate-900 text-white' => $range === $r,
                    'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50' => $range !== $r,
                ])>{{ $r }}</button>
            @endforeach
        </div>
    </div>

    {{-- Underlying tabs --}}
    <div class="flex flex-wrap gap-2">
        @forelse ($underlyings as $u)
            <button wire:click="setUnderlying('{{ $u }}')" @class([
                'rounded-full px-4 py-1.5 text-sm font-semibold transition',
                'bg-primary-600 text-white' => $underlying === $u,
                'bg-white text-slate-600 border border-slate-200 hover:bg-slate-50' => $underlying !== $u,
            ])>{{ $u }}</button>
        @empty
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
                No option-chain history yet — run <code class="font-mono">market:backfill-bhavcopy</code>.
            </div>
        @endforelse
    </div>

    @if ($summary['last'])
        @php($last = $summary['last'])
        @php($gap = $last->maxPainGapPct())
        {{-- Summary tiles --}}
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">Last price</div>
                <div class="mt-0.5 text-lg font-semibold text-slate-900">{{ number_format($last->futureRef, 1) }}</div>
                <div class="text-[11px] text-slate-400">{{ \Illuminate\Support\Carbon::parse($last->date)->format('d M Y') }}</div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">Max pain</div>
                <div class="mt-0.5 text-lg font-semibold text-slate-900">{{ number_format($last->maxPain, 0) }}</div>
                <div @class(['text-[11px] font-medium', 'text-emerald-600' => $gap > 0, 'text-rose-600' => $gap < 0, 'text-slate-400' => ! $gap])>
                    {{ $gap > 0 ? '+' : '' }}{{ $gap }}% vs price
                </div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">PCR full</div>
                <div class="mt-0.5 text-lg font-semibold text-slate-900">{{ $last->pcrFull ?? '—' }}</div>
                <div class="text-[11px] text-slate-400">±5: {{ $last->pcrBand ?? '—' }}</div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">PCR avg ({{ $range }})</div>
                <div class="mt-0.5 text-lg font-semibold text-slate-900">{{ $summary['pcrAvg'] ?? '—' }}</div>
                <div class="text-[11px] text-slate-400">{{ $summary['pcrMin'] }}–{{ $summary['pcrMax'] }}</div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">Pin above price</div>
                <div class="mt-0.5 text-lg font-semibold text-slate-900">{{ $summary['pinAbovePct'] !== null ? $summary['pinAbovePct'].'%' : '—' }}</div>
                <div class="text-[11px] text-slate-400">of {{ $summary['days'] }} days</div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-white px-4 py-3">
                <div class="text-[11px] uppercase tracking-wide text-slate-400">OI (PE / CE)</div>
                <div class="mt-0.5 text-sm font-semibold text-slate-900">{{ number_format($last->totalPeOi / 1e6, 1) }}M / {{ number_format($last->totalCeOi / 1e6, 1) }}M</div>
                <div class="text-[11px] text-slate-400">exp {{ \Illuminate\Support\Carbon::parse($last->expiry)->format('d M') }}</div>
            </div>
        </div>

        {{-- Price vs Max-pain chart --}}
        @if ($priceChart)
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="mb-2 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-slate-800">Price vs Max pain</h2>
                    <div class="flex items-center gap-3 text-xs text-slate-500">
                        <span class="flex items-center gap-1"><span class="h-0.5 w-4 bg-indigo-500"></span>Price</span>
                        <span class="flex items-center gap-1"><span class="h-0.5 w-4 bg-amber-500"></span>Max pain</span>
                    </div>
                </div>
                <svg viewBox="-58 -12 1075 {{ $priceChart['h'] + 40 }}" class="w-full" style="height:240px">
                    @foreach ($priceChart['yticks'] as $t)
                        <line x1="0" y1="{{ $t['y'] }}" x2="1000" y2="{{ $t['y'] }}" stroke="#f1f5f9" stroke-width="1" vector-effect="non-scaling-stroke" />
                        <text x="-8" y="{{ $t['y'] + 3 }}" text-anchor="end" font-size="11" fill="#94a3b8">{{ number_format($t['v'], 0) }}</text>
                    @endforeach
                    @foreach ($priceChart['xlabels'] as $l)
                        <text x="{{ $l['x'] }}" y="{{ $priceChart['h'] + 20 }}" text-anchor="middle" font-size="11" fill="#94a3b8">{{ $l['label'] }}</text>
                    @endforeach
                    <polyline points="{{ $priceChart['maxpain'] }}" fill="none" stroke="#f59e0b" stroke-width="2" vector-effect="non-scaling-stroke" />
                    <polyline points="{{ $priceChart['price'] }}" fill="none" stroke="#6366f1" stroke-width="2" vector-effect="non-scaling-stroke" />
                </svg>
            </div>
        @endif

        {{-- PCR chart --}}
        @if ($pcrChart)
            <div class="rounded-xl border border-slate-200 bg-white p-4">
                <div class="mb-2 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-slate-800">PCR (put/call OI)</h2>
                    <div class="flex items-center gap-3 text-xs text-slate-500">
                        <span class="flex items-center gap-1"><span class="h-0.5 w-4 bg-emerald-500"></span>Full</span>
                        <span class="flex items-center gap-1"><span class="h-0.5 w-4 bg-sky-400"></span>±5</span>
                        <span class="flex items-center gap-1"><span class="h-0 w-4 border-t border-dashed border-slate-400"></span>1.0</span>
                    </div>
                </div>
                <svg viewBox="-58 -12 1075 {{ $pcrChart['h'] + 40 }}" class="w-full" style="height:170px">
                    <line x1="0" y1="{{ $pcrChart['oneY'] }}" x2="1000" y2="{{ $pcrChart['oneY'] }}" stroke="#94a3b8" stroke-width="1" stroke-dasharray="4 4" vector-effect="non-scaling-stroke" />
                    <text x="-8" y="{{ $pcrChart['oneY'] + 3 }}" text-anchor="end" font-size="11" fill="#94a3b8">1.0</text>
                    <text x="-8" y="13" text-anchor="end" font-size="11" fill="#cbd5e1">{{ number_format($pcrChart['max'], 1) }}</text>
                    <text x="-8" y="{{ $pcrChart['h'] }}" text-anchor="end" font-size="11" fill="#cbd5e1">{{ number_format($pcrChart['min'], 1) }}</text>
                    @foreach ($pcrChart['xlabels'] as $l)
                        <text x="{{ $l['x'] }}" y="{{ $pcrChart['h'] + 20 }}" text-anchor="middle" font-size="11" fill="#94a3b8">{{ $l['label'] }}</text>
                    @endforeach
                    <polyline points="{{ $pcrChart['band'] }}" fill="none" stroke="#38bdf8" stroke-width="1.5" vector-effect="non-scaling-stroke" />
                    <polyline points="{{ $pcrChart['full'] }}" fill="none" stroke="#10b981" stroke-width="2" vector-effect="non-scaling-stroke" />
                </svg>
            </div>
        @endif

        {{-- Daily table --}}
        <div class="rounded-xl border border-slate-200 bg-white">
            <div class="max-h-96 overflow-y-auto">
                <table class="min-w-full divide-y divide-slate-100 text-sm">
                    <thead class="sticky top-0 bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th class="px-3 py-2 font-medium">Date</th>
                            <th class="px-3 py-2 font-medium">Expiry</th>
                            <th class="px-3 py-2 text-right font-medium">Price</th>
                            <th class="px-3 py-2 text-right font-medium">ATM</th>
                            <th class="px-3 py-2 text-right font-medium">PCR</th>
                            <th class="px-3 py-2 text-right font-medium">±5</th>
                            <th class="px-3 py-2 text-right font-medium">Max pain</th>
                            <th class="px-3 py-2 text-right font-medium">Gap</th>
                            <th class="px-3 py-2 text-right font-medium">PE / CE OI</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach ($series as $p)
                            @php($g = $p->maxPainGapPct())
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-1.5 text-slate-700">{{ \Illuminate\Support\Carbon::parse($p->date)->format('d M y') }}</td>
                                <td class="px-3 py-1.5 text-slate-400">{{ \Illuminate\Support\Carbon::parse($p->expiry)->format('d M') }}</td>
                                <td class="px-3 py-1.5 text-right font-medium text-slate-800">{{ number_format($p->futureRef, 0) }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-500">{{ number_format($p->atmStrike, 0) }}</td>
                                <td class="px-3 py-1.5 text-right font-medium text-slate-800">{{ $p->pcrFull ?? '—' }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-500">{{ $p->pcrBand ?? '—' }}</td>
                                <td class="px-3 py-1.5 text-right text-slate-800">{{ number_format($p->maxPain, 0) }}</td>
                                <td @class(['px-3 py-1.5 text-right font-medium', 'text-emerald-600' => $g > 0, 'text-rose-600' => $g < 0, 'text-slate-400' => ! $g])>{{ $g > 0 ? '+' : '' }}{{ $g }}%</td>
                                <td class="px-3 py-1.5 text-right text-slate-500">{{ number_format($p->totalPeOi / 1e6, 1) }} / {{ number_format($p->totalCeOi / 1e6, 1) }}M</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
