<div wire:poll.30s class="min-h-full">
    {{-- Top bar --}}
    <header class="sticky top-0 z-30 flex flex-wrap items-center justify-between gap-3 border-b border-slate-700 bg-slate-900 px-5 py-2.5">
        <div class="flex items-center gap-5">
            <a href="{{ route('dashboard') }}" class="text-xs text-slate-400 hover:text-slate-200">← Admin</a>
            <span class="text-sm font-bold tracking-[0.25em] text-white">OI&nbsp;TERMINAL</span>
            <div class="flex items-center gap-1 rounded-lg bg-slate-800/70 p-1">
                @foreach ($instruments as $i)
                    <button wire:click="setInstrument('{{ $i }}')" @class([
                        'rounded-md px-3 py-1 text-xs font-semibold transition',
                        'bg-white text-slate-900' => $instrument === $i,
                        'text-slate-300 hover:bg-slate-700/60 hover:text-white' => $instrument !== $i,
                    ])>{{ $i }}</button>
                @endforeach
            </div>
        </div>
        @if ($view)
            <span class="flex items-center gap-2 rounded-md bg-slate-800/70 px-3 py-1 text-xs font-medium text-slate-300">
                <span class="h-2 w-2 animate-pulse rounded-full bg-emerald-400"></span>
                Live · {{ $view->currentAt->format('H:i:s') }} IST
            </span>
        @endif
    </header>

    @unless ($view)
        <div class="flex h-[70vh] items-center justify-center px-4 text-center">
            <div>
                <div class="text-lg font-semibold text-slate-200">Waiting for today's baseline + captures</div>
                <p class="mt-1 text-sm text-slate-400">{{ $instrument }} migration needs the session's opening baseline and at least one live capture. It populates once the market is open and capture is running.</p>
            </div>
        </div>
    @else
        @php($s = $view->structure)
        <div class="space-y-3 p-5">
            {{-- Row 1 — Market Structure Header --}}
            <section class="flex flex-wrap items-stretch divide-x divide-slate-800 overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="px-5 py-3">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">Instrument</div>
                    <div class="text-2xl font-bold text-white">{{ $view->instrument }}</div>
                </div>
                <div class="px-5 py-3">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">Spot (fut)</div>
                    <div class="text-2xl font-bold text-white">{{ number_format($view->futureRef, 1) }}</div>
                </div>
                <div class="px-5 py-3">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">Open / Cur ATM</div>
                    <div class="text-lg font-semibold text-slate-300">{{ number_format($s->openAtm, 0) }} <span class="text-slate-600">→</span> <span class="text-white">{{ number_format($s->curAtm, 0) }}</span></div>
                </div>
                <div class="px-5 py-3">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">ATM Shift</div>
                    <div @class([
                        'text-2xl font-bold',
                        'text-emerald-400' => $s->atmShift > 0,
                        'text-rose-400' => $s->atmShift < 0,
                        'text-slate-300' => ! $s->atmShift,
                    ])>{{ $s->atmShift > 0 ? '+' : '' }}{{ number_format($s->atmShift, 0) }}</div>
                </div>
                <div class="px-5 py-3">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">PCR</div>
                    <div class="text-lg font-semibold">
                        <span class="text-slate-400">{{ $s->pcrOpen ?? '—' }}</span>
                        <span class="text-slate-600">→</span>
                        <span class="text-white">{{ $s->pcrCur ?? '—' }}</span>
                        <span @class([
                            'ml-0.5 font-bold',
                            'text-emerald-400' => $s->pcrChange > 0,
                            'text-rose-400' => $s->pcrChange < 0,
                            'text-slate-500' => ! $s->pcrChange,
                        ])>{{ $s->pcrChange > 0 ? '↑' : ($s->pcrChange < 0 ? '↓' : '→') }}</span>
                    </div>
                </div>
                <div class="flex flex-1 items-center justify-between gap-4 px-5 py-3">
                    <div>
                        <div class="text-[11px] font-semibold uppercase tracking-[0.15em] text-slate-300">Market Structure</div>
                        <div @class([
                            'mt-1 inline-block rounded-md px-3 py-1 text-lg font-bold',
                            'bg-emerald-500/15 text-emerald-300 ring-1 ring-inset ring-emerald-500/40' => $tone === 'bull',
                            'bg-rose-500/15 text-rose-300 ring-1 ring-inset ring-rose-500/40' => $tone === 'bear',
                            'bg-amber-500/15 text-amber-300 ring-1 ring-inset ring-amber-500/40' => $tone === 'neutral',
                        ])>{{ $s->classification }}</div>
                    </div>
                    <div class="text-right text-[11px] text-slate-500">
                        <div>Updated <span class="text-slate-300">{{ $view->currentAt->format('H:i:s') }}</span></div>
                        <div>Baseline <span class="text-slate-400">{{ $view->baselineAt->format('H:i') }}</span></div>
                    </div>
                </div>
            </section>

            {{-- Row 2 — Commentary + Bull/Bear Score --}}
            <section class="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <div class="rounded-xl border border-slate-700 bg-slate-900 p-4 lg:col-span-2">
                    <div class="flex items-center justify-between gap-3">
                        <h2 @class([
                            'text-lg font-bold',
                            'text-emerald-300' => $tone === 'bull',
                            'text-rose-300' => $tone === 'bear',
                            'text-amber-300' => $tone === 'neutral',
                        ])>{{ $commentary->headline }}</h2>
                        <span class="shrink-0 rounded-md bg-slate-800 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Confidence {{ $commentary->confidence }}%</span>
                    </div>
                    <p class="mt-2 text-sm leading-relaxed text-slate-200">{{ $commentary->summary }}</p>
                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Observations</div>
                            <ul class="space-y-1 text-xs leading-relaxed text-slate-300">
                                @foreach ($commentary->bullets as $b)<li>• {{ $b }}</li>@endforeach
                            </ul>
                        </div>
                        <div>
                            <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-emerald-400">Opportunities</div>
                            <ul class="space-y-1 text-xs leading-relaxed text-emerald-200/90">
                                @forelse ($commentary->opportunities as $o)<li>+ {{ $o }}</li>@empty<li class="text-slate-600">—</li>@endforelse
                            </ul>
                        </div>
                        <div>
                            <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-rose-400">Risks</div>
                            <ul class="space-y-1 text-xs leading-relaxed text-rose-200/90">
                                @forelse ($commentary->risks as $r)<li>! {{ $r }}</li>@empty<li class="text-slate-600">—</li>@endforelse
                            </ul>
                        </div>
                    </div>
                </div>

                <div class="space-y-3">
                    {{-- Bias meter + score --}}
                    <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                        <div class="flex items-baseline justify-between">
                            <span @class([
                                'text-base font-extrabold uppercase tracking-wide',
                                'text-emerald-400' => $tone === 'bull',
                                'text-rose-400' => $tone === 'bear',
                                'text-amber-400' => $tone === 'neutral',
                            ])>{{ $view->score->label }}</span>
                            <span class="text-sm font-bold text-slate-200">{{ $view->score->meter }}%</span>
                        </div>
                        <div class="mt-2 h-3 overflow-hidden rounded-full bg-slate-800">
                            <div @class([
                                'h-full rounded-full',
                                'bg-emerald-500' => $tone === 'bull',
                                'bg-rose-500' => $tone === 'bear',
                                'bg-amber-500' => $tone === 'neutral',
                            ]) style="width: {{ $view->score->meter }}%"></div>
                        </div>
                        <div class="mt-1 flex justify-between text-[10px] text-slate-500"><span>Bear</span><span>Neutral</span><span>Bull</span></div>

                        <div class="mt-3 flex items-center justify-between border-t border-slate-800 pt-2 text-xs">
                            <span class="font-medium text-emerald-400">Bull {{ $view->score->bull }}</span>
                            <span class="font-medium text-rose-400">Bear {{ $view->score->bear }}</span>
                            <span @class(['font-semibold', 'text-emerald-400' => $view->score->net > 0, 'text-rose-400' => $view->score->net < 0, 'text-slate-400' => ! $view->score->net])>net {{ $view->score->net > 0 ? '+' : '' }}{{ $view->score->net }}</span>
                        </div>
                        <table class="mt-2 w-full text-[11px]">
                            @foreach ($view->score->drivers as $d)
                                <tr>
                                    <td class="py-0.5 capitalize text-slate-400">{{ $d['factor'] }} <span class="text-slate-600">{{ $d['weight'] }}%</span></td>
                                    <td @class(['py-0.5 text-right font-semibold', 'text-emerald-400' => $d['contribution'] > 0, 'text-rose-400' => $d['contribution'] < 0, 'text-slate-600' => ! $d['contribution']])>{{ $d['contribution'] > 0 ? '+' : '' }}{{ $d['contribution'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>

                    {{-- Market Narrative --}}
                    <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                        <div class="mb-2 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Market Narrative</div>
                        <ol class="relative space-y-2 border-l border-slate-700 pl-3">
                            @foreach ($view->narrative as $n)
                                <li class="text-xs">
                                    <span class="font-mono font-semibold text-slate-200">{{ $n['time'] }}</span>
                                    <span class="text-slate-400"> · {{ $n['event'] }}</span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                </div>
            </section>

            {{-- Row 3 — Alert Strip --}}
            <section class="flex flex-wrap items-center gap-2 rounded-xl border border-slate-700 bg-slate-900 px-4 py-3">
                <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Alerts</span>
                @forelse ($view->alerts as $a)
                    <span @class([
                        'rounded-md px-2.5 py-1 text-xs font-medium ring-1 ring-inset',
                        'bg-rose-500/20 text-rose-200 ring-rose-500/40' => $a->side === 'CE',
                        'bg-emerald-500/20 text-emerald-200 ring-emerald-500/40' => $a->side === 'PE',
                        'bg-amber-500/20 text-amber-200 ring-amber-500/40' => $a->side === null,
                    ])>{{ $a->note }}{{ $a->strike ? ' @ '.number_format($a->strike, 0) : '' }}</span>
                @empty
                    <span class="text-xs text-slate-500">No significant migration yet.</span>
                @endforelse
            </section>

            {{-- Row 4 — Institutional Flow + Wall Migration Card --}}
            <section class="grid grid-cols-1 gap-3 lg:grid-cols-3">
                <div class="rounded-xl border border-slate-700 bg-slate-900 p-4 lg:col-span-2">
                    <div class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Institutional Flow</div>
                    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <div><div class="text-[11px] font-medium text-rose-400">Call Writing</div><div class="text-base font-bold text-slate-100">{{ number_format($view->flow->ceWritten / 1e6, 2) }}M</div></div>
                        <div><div class="text-[11px] font-medium text-emerald-400">Call Covering</div><div class="text-base font-bold text-slate-100">{{ number_format($view->flow->ceCovered / 1e6, 2) }}M</div></div>
                        <div><div class="text-[11px] font-medium text-emerald-400">Put Writing</div><div class="text-base font-bold text-slate-100">{{ number_format($view->flow->peWritten / 1e6, 2) }}M</div></div>
                        <div><div class="text-[11px] font-medium text-rose-400">Put Unwinding</div><div class="text-base font-bold text-slate-100">{{ number_format($view->flow->peUnwound / 1e6, 2) }}M</div></div>
                    </div>
                    <div class="mt-4 grid grid-cols-3 gap-4 border-t border-slate-800 pt-3">
                        <div><div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Net CE Flow</div><div @class(['text-lg font-bold', 'text-rose-400' => $view->flow->netCe > 0, 'text-emerald-400' => $view->flow->netCe < 0, 'text-slate-300' => ! $view->flow->netCe])>{{ $view->flow->netCe > 0 ? '+' : '' }}{{ number_format($view->flow->netCe / 1e6, 2) }}M</div></div>
                        <div><div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Net PE Flow</div><div @class(['text-lg font-bold', 'text-emerald-400' => $view->flow->netPe > 0, 'text-rose-400' => $view->flow->netPe < 0, 'text-slate-300' => ! $view->flow->netPe])>{{ $view->flow->netPe > 0 ? '+' : '' }}{{ number_format($view->flow->netPe / 1e6, 2) }}M</div></div>
                        <div><div class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Bias</div><div class="text-xs font-semibold text-slate-200">{{ $view->flow->bias }}</div></div>
                    </div>
                    @if ($view->recentFlow)
                        <div class="mt-3 flex flex-wrap items-center gap-x-6 gap-y-1 border-t border-slate-800 pt-3">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">Since {{ $view->recentSince }}</span>
                            <span class="text-xs text-slate-400">CE <span @class(['font-bold', 'text-rose-400' => $view->recentFlow->netCe > 0, 'text-emerald-400' => $view->recentFlow->netCe < 0, 'text-slate-300' => ! $view->recentFlow->netCe])>{{ $view->recentFlow->netCe > 0 ? '+' : '' }}{{ number_format($view->recentFlow->netCe / 1e6, 2) }}M</span></span>
                            <span class="text-xs text-slate-400">PE <span @class(['font-bold', 'text-emerald-400' => $view->recentFlow->netPe > 0, 'text-rose-400' => $view->recentFlow->netPe < 0, 'text-slate-300' => ! $view->recentFlow->netPe])>{{ $view->recentFlow->netPe > 0 ? '+' : '' }}{{ number_format($view->recentFlow->netPe / 1e6, 2) }}M</span></span>
                            <span class="ml-auto text-xs font-semibold text-slate-200">{{ $view->recentFlow->bias }}</span>
                        </div>
                    @endif
                </div>

                {{-- Wall Migration Card --}}
                <div class="rounded-xl border border-slate-700 bg-slate-900 p-4">
                    <div class="mb-3 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Wall Migration</div>
                    <div class="space-y-4">
                        <div>
                            <div class="text-[11px] font-medium text-rose-400">Call Wall · Resistance</div>
                            <div class="mt-0.5 flex items-center gap-2 text-xl font-bold text-white">
                                {{ number_format($s->callWall->openStrike, 0) }}
                                <span class="text-slate-600">→</span>
                                {{ number_format($s->callWall->curStrike, 0) }}
                                <span @class(['text-sm font-semibold', 'text-emerald-400' => $s->callWall->shift > 0, 'text-rose-400' => $s->callWall->shift < 0, 'text-slate-500' => ! $s->callWall->shift])>{{ $s->callWall->shift > 0 ? '+' : '' }}{{ number_format($s->callWall->shift, 0) }}</span>
                            </div>
                        </div>
                        <div>
                            <div class="text-[11px] font-medium text-emerald-400">Put Wall · Support</div>
                            <div class="mt-0.5 flex items-center gap-2 text-xl font-bold text-white">
                                {{ number_format($s->putWall->openStrike, 0) }}
                                <span class="text-slate-600">→</span>
                                {{ number_format($s->putWall->curStrike, 0) }}
                                <span @class(['text-sm font-semibold', 'text-emerald-400' => $s->putWall->shift > 0, 'text-rose-400' => $s->putWall->shift < 0, 'text-slate-500' => ! $s->putWall->shift])>{{ $s->putWall->shift > 0 ? '+' : '' }}{{ number_format($s->putWall->shift, 0) }}</span>
                            </div>
                        </div>
                        <div class="border-t border-slate-800 pt-3">
                            <div class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Nearest Levels · spot {{ number_format($view->futureRef, 0) }}</div>
                            @if ($view->nearestResistance)
                                <div class="flex items-baseline justify-between text-sm"><span class="font-bold text-rose-300">R {{ number_format($view->nearestResistance->strike, 0) }}</span><span class="text-xs text-slate-400">+{{ number_format($view->nearestResistance->distance, 0) }} · {{ $view->nearestResistance->distancePct }}%</span></div>
                            @endif
                            @if ($view->nearestSupport)
                                <div class="mt-1 flex items-baseline justify-between text-sm"><span class="font-bold text-emerald-300">S {{ number_format($view->nearestSupport->strike, 0) }}</span><span class="text-xs text-slate-400">{{ number_format($view->nearestSupport->distance, 0) }} · {{ $view->nearestSupport->distancePct }}%</span></div>
                            @endif
                        </div>
                    </div>
                </div>
            </section>

            {{-- Row 5 — Support / Resistance --}}
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                @php($srPanels = [
                    ['Support · by OI', 'emerald', $view->supportByOi, 'curPe', false],
                    ['Support · by Addition', 'emerald', $view->supportByAddition, 'peDelta', true],
                    ['Resistance · by OI', 'rose', $view->resistanceByOi, 'curCe', false],
                    ['Resistance · by Addition', 'rose', $view->resistanceByAddition, 'ceDelta', true],
                ])
                @foreach ($srPanels as [$label, $color, $rows, $metric, $bars])
                    <div class="rounded-xl border border-slate-700 bg-slate-900 p-3.5">
                        <div class="mb-2.5 text-[11px] font-semibold uppercase tracking-wider text-{{ $color }}-400">{{ $label }}</div>
                        @if ($bars)
                            @php($max = max(1, (int) $rows->max($metric)))
                            <div class="space-y-2">
                                @forelse ($rows as $row)
                                    <div>
                                        <div class="flex items-baseline justify-between text-xs"><span class="font-bold text-white">{{ number_format($row->strike, 0) }}</span><span class="text-slate-400">{{ number_format($row->{$metric} / 1e6, 2) }}M</span></div>
                                        <div class="mt-0.5 h-1.5 overflow-hidden rounded-full bg-slate-800"><div class="h-full rounded-full bg-{{ $color }}-500" style="width: {{ round($row->{$metric} / $max * 100) }}%"></div></div>
                                    </div>
                                @empty
                                    <div class="text-sm text-slate-600">No additions yet</div>
                                @endforelse
                            </div>
                        @else
                            <table class="w-full text-sm">
                                @forelse ($rows as $row)
                                    <tr>
                                        <td class="py-1 font-bold text-white">{{ number_format($row->strike, 0) }}</td>
                                        <td class="py-1 text-right font-medium text-slate-300">{{ number_format($row->{$metric} / 1e6, 2) }}M</td>
                                    </tr>
                                @empty
                                    <tr><td class="py-1 text-slate-600">—</td></tr>
                                @endforelse
                            </table>
                        @endif
                    </div>
                @endforeach
            </section>

            {{-- Row 6 — OI Migration Table --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-700 px-4 py-2.5">
                    <span class="text-[11px] font-semibold uppercase tracking-wider text-slate-300">OI Migration · ΔOI vs open</span>
                    <input type="search" wire:model.live.debounce.300ms="search" placeholder="search strike…"
                        class="w-40 rounded-md border-slate-700 bg-slate-800 text-xs text-slate-100 placeholder-slate-500 focus:border-slate-500 focus:ring-0">
                </div>
                <div class="max-h-[62vh] overflow-auto">
                    <table class="min-w-full text-xs tabular-nums">
                        <thead class="sticky top-0 z-10 bg-slate-800 text-[11px] font-semibold uppercase tracking-wider text-slate-300">
                            <tr>
                                <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('curCe')">CE OI</th>
                                <th class="px-3 py-2 text-right">CE Open</th>
                                <th class="cursor-pointer px-3 py-2 text-right hover:text-white" wire:click="sortBy('ceDelta')">CE Δ</th>
                                <th class="px-3 py-2 text-right">Signal</th>
                                <th class="cursor-pointer px-3 py-2 text-center hover:text-white" wire:click="sortBy('strike')">Strike</th>
                                <th class="px-3 py-2">Signal</th>
                                <th class="cursor-pointer px-3 py-2 hover:text-white" wire:click="sortBy('peDelta')">PE Δ</th>
                                <th class="px-3 py-2">PE Open</th>
                                <th class="cursor-pointer px-3 py-2 hover:text-white" wire:click="sortBy('curPe')">PE OI</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tableRows as $r)
                                <tr @class([
                                    'border-b border-slate-800/60',
                                    'bg-amber-500/15 ring-1 ring-inset ring-amber-400/60' => $r['isAtm'],
                                    'odd:bg-white/[0.015] hover:bg-slate-800/50' => ! $r['isAtm'],
                                ])>
                                    <td class="px-3 py-1.5 text-right font-medium text-slate-200">{{ $r['curCe'] }}</td>
                                    <td class="px-3 py-1.5 text-right text-slate-400">{{ $r['openCe'] }}</td>
                                    <td @class(['px-3 py-1.5 text-right font-bold', 'text-rose-300' => $r['ceTone'] === 'bear', 'text-emerald-300' => $r['ceTone'] === 'bull', 'text-slate-600' => $r['ceTone'] === 'flat']) style="{{ $r['ceHeat'] }}">{{ $r['ceDelta'] }}</td>
                                    <td @class(['px-3 py-1.5 text-right text-[11px] font-medium', 'text-rose-400' => $r['ceSignal'] === 'Call Writing', 'text-emerald-400' => $r['ceSignal'] === 'Call Covering', 'text-slate-600' => $r['ceSignal'] === '—'])>{{ $r['ceSignal'] }}</td>
                                    <td @class([
                                        'px-3 py-1.5 text-center font-bold',
                                        'text-amber-300' => $r['isAtm'],
                                        'text-rose-300' => $r['isCallWall'] && ! $r['isAtm'],
                                        'text-emerald-300' => $r['isPutWall'] && ! $r['isAtm'],
                                        'text-slate-100' => ! $r['isAtm'] && ! $r['isCallWall'] && ! $r['isPutWall'],
                                    ])>
                                        {{ number_format($r['strike'], 0) }}
                                        @if ($r['isCallWall'])<span class="ml-1 rounded bg-rose-500/20 px-1 text-[9px] font-bold text-rose-300">CW</span>@endif
                                        @if ($r['isPutWall'])<span class="ml-1 rounded bg-emerald-500/20 px-1 text-[9px] font-bold text-emerald-300">PW</span>@endif
                                        @if ($r['isAtm'])<span class="ml-1 rounded bg-amber-500/20 px-1 text-[9px] font-bold text-amber-300">ATM</span>@endif
                                    </td>
                                    <td @class(['px-3 py-1.5 text-[11px] font-medium', 'text-emerald-400' => $r['peSignal'] === 'Put Writing', 'text-rose-400' => $r['peSignal'] === 'Put Unwinding', 'text-slate-600' => $r['peSignal'] === '—'])>{{ $r['peSignal'] }}</td>
                                    <td @class(['px-3 py-1.5 font-bold', 'text-emerald-300' => $r['peTone'] === 'bull', 'text-rose-300' => $r['peTone'] === 'bear', 'text-slate-600' => $r['peTone'] === 'flat']) style="{{ $r['peHeat'] }}">{{ $r['peDelta'] }}</td>
                                    <td class="px-3 py-1.5 text-slate-400">{{ $r['openPe'] }}</td>
                                    <td class="px-3 py-1.5 font-medium text-slate-200">{{ $r['curPe'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Row 7 — Migration Timeline --}}
            <section class="overflow-hidden rounded-xl border border-slate-700 bg-slate-900">
                <div class="border-b border-slate-700 px-4 py-2.5 text-[11px] font-semibold uppercase tracking-wider text-slate-300">Migration Timeline</div>
                <div class="max-h-64 overflow-auto">
                    <table class="min-w-full text-xs tabular-nums">
                        <thead class="sticky top-0 bg-slate-800 text-[11px] font-semibold uppercase tracking-wider text-slate-300">
                            <tr>
                                <th class="px-4 py-2 text-left">Time</th>
                                <th class="px-4 py-2 text-right">ATM</th>
                                <th class="px-4 py-2 text-right">PCR</th>
                                <th class="px-4 py-2 text-right text-rose-400">Call Wall</th>
                                <th class="px-4 py-2 text-right text-emerald-400">Put Wall</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($view->timeline as $t)
                                <tr class="border-b border-slate-800/60 odd:bg-white/[0.015] hover:bg-slate-800/50">
                                    <td class="px-4 py-1.5 font-medium text-slate-200">{{ $t->time }}</td>
                                    <td class="px-4 py-1.5 text-right text-slate-100">{{ number_format($t->atm, 0) }}</td>
                                    <td class="px-4 py-1.5 text-right text-slate-300">{{ $t->pcr ?? '—' }}</td>
                                    <td class="px-4 py-1.5 text-right font-medium text-rose-300">{{ number_format($t->ceWall, 0) }}</td>
                                    <td class="px-4 py-1.5 text-right font-medium text-emerald-300">{{ number_format($t->peWall, 0) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Future placeholder --}}
            <section class="rounded-xl border border-dashed border-slate-800 bg-slate-900/50 px-4 py-6 text-center">
                <div class="text-sm font-semibold text-slate-400">OI Replay (Coming Soon)</div>
                <p class="mt-0.5 text-xs text-slate-600">The migration engine + commentary snapshots already capture the data this will replay.</p>
            </section>
        </div>
    @endunless
</div>
