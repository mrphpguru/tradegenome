<div wire:poll.30s class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-800 bg-slate-900/90 px-4 py-2 backdrop-blur">
        <div class="flex items-center gap-4">
            <a href="{{ route('dashboard') }}" class="text-xs text-slate-500 hover:text-slate-300">← Admin</a>
            <span class="text-sm font-bold tracking-[0.2em] text-slate-100">OI&nbsp;TERMINAL</span>
            <div class="flex items-center gap-1">
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class([
                        'rounded px-2.5 py-1 text-xs font-semibold transition',
                        'bg-slate-100 text-slate-900' => $instrument === $i,
                        'text-slate-400 hover:bg-slate-800 hover:text-slate-200' => $instrument !== $i,
                    ])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        <div class="flex items-center gap-3">
            @if ($view)
                <span class="flex items-center gap-1.5 text-xs text-slate-400">
                    <span class="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-400"></span>
                    Live · {{ $view->currentAt->format('H:i:s') }}
                </span>
            @endif
        </div>
    </header>

    @unless ($view)
        <div class="flex h-[70vh] items-center justify-center px-4 text-center">
            <div>
                <div class="text-lg font-semibold text-slate-300">Waiting for today's baseline + captures</div>
                <p class="mt-1 text-sm text-slate-500">{{ $instrument }} migration needs the session's opening baseline and at least one live capture. It populates once the market is open and capture is running.</p>
            </div>
        </div>
    @else
        @php($s = $view->structure)
        <div class="space-y-3 p-4">
            {{-- Row 1 — Market Structure Header --}}
            <section class="grid grid-cols-2 gap-3 rounded-lg border border-slate-800 bg-slate-900 p-4 sm:grid-cols-4 lg:grid-cols-7">
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">Instrument</div>
                    <div class="text-2xl font-bold text-slate-100">{{ $view->instrument }}</div>
                </div>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">Spot (fut)</div>
                    <div class="text-xl font-semibold text-slate-100">{{ number_format($view->futureRef, 1) }}</div>
                </div>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">Opening ATM</div>
                    <div class="text-xl font-semibold text-slate-300">{{ number_format($s->openAtm, 0) }}</div>
                </div>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">Current ATM</div>
                    <div class="text-xl font-semibold text-slate-100">{{ number_format($s->curAtm, 0) }}</div>
                </div>
                <div>
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">ATM Shift</div>
                    <div @class([
                        'text-xl font-bold',
                        'text-emerald-400' => $s->atmShift > 0,
                        'text-rose-400' => $s->atmShift < 0,
                        'text-amber-400' => ! $s->atmShift,
                    ])>{{ $s->atmShift > 0 ? '+' : '' }}{{ number_format($s->atmShift, 0) }}</div>
                </div>
                <div class="col-span-2">
                    <div class="text-[10px] uppercase tracking-wider text-slate-500">Market Structure</div>
                    <div @class([
                        'mt-0.5 inline-block rounded px-2.5 py-1 text-base font-bold',
                        'bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-500/40' => $tone === 'bull',
                        'bg-rose-500/15 text-rose-300 ring-1 ring-rose-500/40' => $tone === 'bear',
                        'bg-amber-500/15 text-amber-300 ring-1 ring-amber-500/40' => $tone === 'neutral',
                    ])>{{ $s->classification }}</div>
                    <div class="mt-0.5 text-[10px] text-slate-500">Updated {{ $view->currentAt->format('H:i:s') }} · baseline {{ $view->baselineAt->format('H:i') }}</div>
                </div>
            </section>

            {{-- Row 2 — Commentary + Bull/Bear Score --}}
            <section class="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <div class="lg:col-span-2 rounded-lg border border-slate-800 bg-slate-900 p-4">
                    <div class="flex items-center justify-between">
                        <h2 @class([
                            'text-lg font-bold',
                            'text-emerald-300' => $tone === 'bull',
                            'text-rose-300' => $tone === 'bear',
                            'text-amber-300' => $tone === 'neutral',
                        ])>{{ $commentary->headline }}</h2>
                        <span class="rounded bg-slate-800 px-2 py-0.5 text-[10px] uppercase tracking-wider text-slate-400">Confidence {{ $commentary->confidence }}%</span>
                    </div>
                    <p class="mt-2 text-sm leading-relaxed text-slate-300">{{ $commentary->summary }}</p>
                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div>
                            <div class="mb-1 text-[10px] uppercase tracking-wider text-slate-500">Observations</div>
                            <ul class="space-y-1 text-xs text-slate-400">
                                @foreach ($commentary->bullets as $b)<li>• {{ $b }}</li>@endforeach
                            </ul>
                        </div>
                        <div>
                            <div class="mb-1 text-[10px] uppercase tracking-wider text-emerald-500">Opportunities</div>
                            <ul class="space-y-1 text-xs text-slate-400">
                                @forelse ($commentary->opportunities as $o)<li class="text-emerald-300/90">+ {{ $o }}</li>@empty<li class="text-slate-600">—</li>@endforelse
                            </ul>
                        </div>
                        <div>
                            <div class="mb-1 text-[10px] uppercase tracking-wider text-rose-500">Risks</div>
                            <ul class="space-y-1 text-xs text-slate-400">
                                @forelse ($commentary->risks as $r)<li class="text-rose-300/90">! {{ $r }}</li>@empty<li class="text-slate-600">—</li>@endforelse
                            </ul>
                        </div>
                    </div>
                </div>

                <div class="rounded-lg border border-slate-800 bg-slate-900 p-4">
                    <div class="mb-3 flex items-baseline justify-between">
                        <span class="text-[10px] uppercase tracking-wider text-slate-500">Bull / Bear Score</span>
                        <span class="text-xs text-slate-400">net {{ $view->score->net > 0 ? '+' : '' }}{{ $view->score->net }}</span>
                    </div>
                    <div class="space-y-2">
                        <div>
                            <div class="flex justify-between text-xs"><span class="text-emerald-400">Bull</span><span class="font-semibold text-emerald-300">{{ $view->score->bull }}</span></div>
                            <div class="mt-1 h-2 overflow-hidden rounded bg-slate-800"><div class="h-full bg-emerald-500" style="width: {{ $view->score->bull }}%"></div></div>
                        </div>
                        <div>
                            <div class="flex justify-between text-xs"><span class="text-rose-400">Bear</span><span class="font-semibold text-rose-300">{{ $view->score->bear }}</span></div>
                            <div class="mt-1 h-2 overflow-hidden rounded bg-slate-800"><div class="h-full bg-rose-500" style="width: {{ $view->score->bear }}%"></div></div>
                        </div>
                    </div>
                    <div class="mt-3 border-t border-slate-800 pt-2">
                        <div class="mb-1 text-[10px] uppercase tracking-wider text-slate-500">Drivers</div>
                        <table class="w-full text-[11px] text-slate-400">
                            @foreach ($view->score->drivers as $d)
                                <tr>
                                    <td class="py-0.5 capitalize">{{ $d['factor'] }} <span class="text-slate-600">({{ $d['weight'] }}%)</span></td>
                                    <td @class(['py-0.5 text-right font-medium', 'text-emerald-400' => $d['contribution'] > 0, 'text-rose-400' => $d['contribution'] < 0, 'text-slate-500' => ! $d['contribution']])>{{ $d['contribution'] > 0 ? '+' : '' }}{{ $d['contribution'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </div>
            </section>

            {{-- Row 3 — Alert Strip --}}
            <section class="flex flex-wrap items-center gap-2 rounded-lg border border-slate-800 bg-slate-900 px-4 py-2.5">
                <span class="text-[10px] uppercase tracking-wider text-slate-500">Alerts</span>
                @forelse ($view->alerts as $a)
                    <span @class([
                        'rounded px-2 py-0.5 text-xs font-medium',
                        'bg-rose-500/15 text-rose-300' => $a->side === 'CE',
                        'bg-emerald-500/15 text-emerald-300' => $a->side === 'PE',
                        'bg-amber-500/15 text-amber-300' => $a->side === null,
                    ])>{{ $a->note }}{{ $a->strike ? ' @ '.number_format($a->strike, 0) : '' }}</span>
                @empty
                    <span class="text-xs text-slate-600">No significant migration yet.</span>
                @endforelse
            </section>

            {{-- Row 4 — Institutional Flow + Wall Migration Card --}}
            <section class="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <div class="lg:col-span-2 rounded-lg border border-slate-800 bg-slate-900 p-4">
                    <div class="mb-2 text-[10px] uppercase tracking-wider text-slate-500">Institutional Flow</div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div><div class="text-[10px] text-rose-400">Call Writing</div><div class="text-sm font-semibold text-slate-200">{{ number_format($view->flow->ceWritten / 1e6, 2) }}M</div></div>
                        <div><div class="text-[10px] text-emerald-400">Call Covering</div><div class="text-sm font-semibold text-slate-200">{{ number_format($view->flow->ceCovered / 1e6, 2) }}M</div></div>
                        <div><div class="text-[10px] text-emerald-400">Put Writing</div><div class="text-sm font-semibold text-slate-200">{{ number_format($view->flow->peWritten / 1e6, 2) }}M</div></div>
                        <div><div class="text-[10px] text-rose-400">Put Unwinding</div><div class="text-sm font-semibold text-slate-200">{{ number_format($view->flow->peUnwound / 1e6, 2) }}M</div></div>
                    </div>
                    <div class="mt-3 grid grid-cols-3 gap-3 border-t border-slate-800 pt-3">
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-500">Net CE Flow</div><div @class(['text-base font-bold', 'text-rose-400' => $view->flow->netCe > 0, 'text-emerald-400' => $view->flow->netCe < 0, 'text-slate-300' => ! $view->flow->netCe])>{{ $view->flow->netCe > 0 ? '+' : '' }}{{ number_format($view->flow->netCe / 1e6, 2) }}M</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-500">Net PE Flow</div><div @class(['text-base font-bold', 'text-emerald-400' => $view->flow->netPe > 0, 'text-rose-400' => $view->flow->netPe < 0, 'text-slate-300' => ! $view->flow->netPe])>{{ $view->flow->netPe > 0 ? '+' : '' }}{{ number_format($view->flow->netPe / 1e6, 2) }}M</div></div>
                        <div><div class="text-[10px] uppercase tracking-wider text-slate-500">Bias</div><div class="text-xs font-medium text-slate-300">{{ $view->flow->bias }}</div></div>
                    </div>
                </div>

                {{-- Wall Migration Card --}}
                <div class="rounded-lg border border-slate-800 bg-slate-900 p-4">
                    <div class="mb-2 text-[10px] uppercase tracking-wider text-slate-500">Wall Migration</div>
                    <div class="space-y-3">
                        <div>
                            <div class="text-[10px] text-rose-400">Call Wall (Resistance)</div>
                            <div class="flex items-center gap-2 text-lg font-bold text-slate-100">
                                {{ number_format($s->callWall->openStrike, 0) }}
                                <span class="text-slate-500">→</span>
                                {{ number_format($s->callWall->curStrike, 0) }}
                                <span @class(['text-xs', 'text-emerald-400' => $s->callWall->shift > 0, 'text-rose-400' => $s->callWall->shift < 0, 'text-slate-500' => ! $s->callWall->shift])>{{ $s->callWall->shift > 0 ? '+' : '' }}{{ number_format($s->callWall->shift, 0) }}</span>
                            </div>
                        </div>
                        <div>
                            <div class="text-[10px] text-emerald-400">Put Wall (Support)</div>
                            <div class="flex items-center gap-2 text-lg font-bold text-slate-100">
                                {{ number_format($s->putWall->openStrike, 0) }}
                                <span class="text-slate-500">→</span>
                                {{ number_format($s->putWall->curStrike, 0) }}
                                <span @class(['text-xs', 'text-emerald-400' => $s->putWall->shift > 0, 'text-rose-400' => $s->putWall->shift < 0, 'text-slate-500' => ! $s->putWall->shift])>{{ $s->putWall->shift > 0 ? '+' : '' }}{{ number_format($s->putWall->shift, 0) }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            {{-- Row 5 — Support / Resistance --}}
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @php($srPanels = [
                    ['Support · by OI', 'emerald', $view->supportByOi, 'curPe'],
                    ['Support · by Addition', 'emerald', $view->supportByAddition, 'peDelta'],
                    ['Resistance · by OI', 'rose', $view->resistanceByOi, 'curCe'],
                    ['Resistance · by Addition', 'rose', $view->resistanceByAddition, 'ceDelta'],
                ])
                @foreach ($srPanels as [$label, $color, $rows, $metric])
                    <div class="rounded-lg border border-slate-800 bg-slate-900 p-3">
                        <div class="mb-2 text-[10px] uppercase tracking-wider text-{{ $color }}-400">{{ $label }}</div>
                        <table class="w-full text-xs">
                            @forelse ($rows as $row)
                                <tr>
                                    <td class="py-0.5 font-semibold text-slate-200">{{ number_format($row->strike, 0) }}</td>
                                    <td class="py-0.5 text-right text-slate-400">{{ number_format($row->{$metric} / 1e6, 2) }}M</td>
                                </tr>
                            @empty
                                <tr><td class="py-1 text-slate-600">—</td></tr>
                            @endforelse
                        </table>
                    </div>
                @endforeach
            </section>

            {{-- Row 6 — OI Migration Table --}}
            <section class="rounded-lg border border-slate-800 bg-slate-900">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 px-4 py-2">
                    <span class="text-[10px] uppercase tracking-wider text-slate-500">OI Migration · ΔOI vs open</span>
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="strike…"
                        class="w-32 rounded border-slate-700 bg-slate-800 text-xs text-slate-200 placeholder-slate-500 focus:border-slate-500 focus:ring-0">
                </div>
                <div class="max-h-[60vh] overflow-auto">
                    <table class="min-w-full text-xs tabular-nums">
                        <thead class="sticky top-0 z-10 bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400">
                            <tr>
                                <th class="cursor-pointer px-2 py-1.5 text-right" wire:click="sortBy('curCe')">CE OI</th>
                                <th class="px-2 py-1.5 text-right">CE Open</th>
                                <th class="cursor-pointer px-2 py-1.5 text-right" wire:click="sortBy('ceDelta')">CE Δ</th>
                                <th class="px-2 py-1.5 text-right">Signal</th>
                                <th class="cursor-pointer px-3 py-1.5 text-center" wire:click="sortBy('strike')">Strike</th>
                                <th class="px-2 py-1.5">Signal</th>
                                <th class="cursor-pointer px-2 py-1.5" wire:click="sortBy('peDelta')">PE Δ</th>
                                <th class="px-2 py-1.5">PE Open</th>
                                <th class="cursor-pointer px-2 py-1.5" wire:click="sortBy('curPe')">PE OI</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            @foreach ($tableRows as $r)
                                <tr @class([
                                    'hover:bg-slate-800/40',
                                    'sticky top-[26px] z-[5] bg-slate-800 ring-1 ring-amber-500/50' => $r['isAtm'],
                                ])>
                                    <td class="px-2 py-1 text-right text-slate-300">{{ $r['curCe'] }}</td>
                                    <td class="px-2 py-1 text-right text-slate-500">{{ $r['openCe'] }}</td>
                                    <td class="px-2 py-1 text-right font-medium text-slate-200" style="{{ $r['ceHeat'] }}">{{ $r['ceDelta'] }}</td>
                                    <td @class(['px-2 py-1 text-right text-[11px]', 'text-rose-400' => $r['ceSignal'] === 'Call Writing', 'text-emerald-400' => $r['ceSignal'] === 'Call Covering', 'text-slate-600' => $r['ceSignal'] === '—'])>{{ $r['ceSignal'] }}</td>
                                    <td @class([
                                        'px-3 py-1 text-center font-bold',
                                        'text-amber-300' => $r['isAtm'],
                                        'text-rose-300' => $r['isCallWall'] && ! $r['isAtm'],
                                        'text-emerald-300' => $r['isPutWall'] && ! $r['isAtm'],
                                        'text-slate-200' => ! $r['isAtm'] && ! $r['isCallWall'] && ! $r['isPutWall'],
                                    ])>
                                        {{ number_format($r['strike'], 0) }}
                                        @if ($r['isCallWall'])<span class="ml-0.5 text-[9px] text-rose-500">CW</span>@endif
                                        @if ($r['isPutWall'])<span class="ml-0.5 text-[9px] text-emerald-500">PW</span>@endif
                                        @if ($r['isAtm'])<span class="ml-0.5 text-[9px] text-amber-500">ATM</span>@endif
                                    </td>
                                    <td @class(['px-2 py-1 text-[11px]', 'text-emerald-400' => $r['peSignal'] === 'Put Writing', 'text-rose-400' => $r['peSignal'] === 'Put Unwinding', 'text-slate-600' => $r['peSignal'] === '—'])>{{ $r['peSignal'] }}</td>
                                    <td class="px-2 py-1 font-medium text-slate-200" style="{{ $r['peHeat'] }}">{{ $r['peDelta'] }}</td>
                                    <td class="px-2 py-1 text-slate-500">{{ $r['openPe'] }}</td>
                                    <td class="px-2 py-1 text-slate-300">{{ $r['curPe'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Row 7 — Migration Timeline --}}
            <section class="rounded-lg border border-slate-800 bg-slate-900">
                <div class="border-b border-slate-800 px-4 py-2 text-[10px] uppercase tracking-wider text-slate-500">Migration Timeline</div>
                <div class="max-h-64 overflow-auto">
                    <table class="min-w-full text-xs tabular-nums">
                        <thead class="sticky top-0 bg-slate-800 text-[10px] uppercase tracking-wider text-slate-400">
                            <tr>
                                <th class="px-3 py-1.5 text-left">Time</th>
                                <th class="px-3 py-1.5 text-right">ATM</th>
                                <th class="px-3 py-1.5 text-right">PCR</th>
                                <th class="px-3 py-1.5 text-right text-rose-400">Call Wall</th>
                                <th class="px-3 py-1.5 text-right text-emerald-400">Put Wall</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/70">
                            @foreach ($view->timeline as $t)
                                <tr class="hover:bg-slate-800/40">
                                    <td class="px-3 py-1 text-slate-300">{{ $t->time }}</td>
                                    <td class="px-3 py-1 text-right text-slate-200">{{ number_format($t->atm, 0) }}</td>
                                    <td class="px-3 py-1 text-right text-slate-300">{{ $t->pcr ?? '—' }}</td>
                                    <td class="px-3 py-1 text-right text-rose-300">{{ number_format($t->ceWall, 0) }}</td>
                                    <td class="px-3 py-1 text-right text-emerald-300">{{ number_format($t->peWall, 0) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Future placeholder --}}
            <section class="rounded-lg border border-dashed border-slate-800 bg-slate-900/40 px-4 py-6 text-center">
                <div class="text-sm font-semibold text-slate-500">OI Replay (Coming Soon)</div>
                <p class="mt-0.5 text-xs text-slate-600">The migration engine + commentary snapshots already capture the data this will replay.</p>
            </section>
        </div>
    @endunless
</div>
