<x-app-layout>
    <div class="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">

        {{-- ═══ HEADER ═══ --}}
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Trader's Cockpit</h1>
                <p class="text-sm text-slate-500">Price · breadth · OI structure · what changed — for your trade.</p>
            </div>
            <div class="flex items-center gap-3">
                <div class="relative">
                    <select class="appearance-none rounded-xl border border-slate-200 bg-white pl-4 pr-10 py-2.5 text-sm font-semibold text-slate-900 shadow-sm focus:border-primary-400 focus:outline-none focus:ring-2 focus:ring-primary-100 cursor-pointer">
                        <option selected>NIFTY · NSE Index</option>
                        <option>BANKNIFTY · NSE Index</option>
                        <option>Natural Gas · COMEX</option>
                        <option>Crude Oil · MCX</option>
                        <option>SENSEX · BSE Index</option>
                    </select>
                    <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </span>
                </div>
                <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                    Broker connected
                </span>
            </div>
        </div>

        {{-- ═══ NIFTY COCKPIT ═══ --}}
        {{-- Top bar --}}
        <div class="flex items-center justify-between gap-2">
            <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 text-sm font-medium text-slate-400 transition hover:text-slate-700">‹ Markets</a>
            <div class="flex items-center gap-2">
                <span class="text-lg font-bold tracking-tight text-slate-900">NIFTY</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                    LIVE
                </span>
            </div>
            <div class="inline-flex rounded-full bg-slate-100 p-0.5 text-xs">
                <span class="rounded-full bg-white px-3 py-1 font-semibold text-slate-900 shadow-sm">Simple</span>
                <span class="rounded-full px-3 py-1 font-semibold text-slate-400">Pro</span>
            </div>
        </div>

        {{-- ═══ 1 · CURRENT OPPORTUNITY — hero ═══ --}}
        <div class="relative overflow-hidden rounded-2xl border-2 border-primary-200 bg-gradient-to-br from-primary-50 via-white to-white p-6 shadow-md lg:p-8">
            <span class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-primary-500/0 via-primary-500 to-primary-500/0"></span>
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold uppercase tracking-[0.14em] text-primary-600">Current Opportunity</span>
                <span class="rounded-full bg-emerald-50 px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-emerald-700 ring-1 ring-emerald-200">Active</span>
            </div>
            <h2 class="mt-3 text-3xl font-bold tracking-tight text-slate-900 lg:text-4xl">Pullback Continuation</h2>
            <div class="mt-3 flex flex-wrap items-center gap-4">
                <span class="inline-flex items-center gap-2 rounded-xl bg-emerald-50 px-3.5 py-1.5 text-sm font-semibold text-emerald-700 ring-1 ring-emerald-200">
                    <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                    71% reliability (n=84)
                </span>
                <span class="inline-flex items-center gap-1.5 text-sm text-slate-500">
                    <span class="h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                    Environment: Trending
                </span>
            </div>
            <div class="mt-4 grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Current State</div>
                    <div class="mt-0.5 text-sm font-semibold text-slate-900">Price testing support</div>
                </div>
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Environment</div>
                    <div class="mt-0.5 text-sm font-semibold text-slate-900">Trending</div>
                </div>
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Historical Reliability</div>
                    <div class="mt-0.5 text-sm font-semibold text-slate-900">71% (84 samples)</div>
                </div>
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Why It Matters</div>
                    <div class="mt-0.5 text-sm leading-relaxed text-slate-600">This setup has historically performed well when price pulls back inside an established trend.</div>
                </div>
            </div>

            {{-- What To Watch strip --}}
            <div class="mt-5 border-t border-primary-100 pt-4">
                <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-primary-600">What To Watch</div>
                <div class="mt-2 grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Barrier Above</div>
                        <div class="mt-0.5 font-mono text-sm font-semibold text-slate-900">25,000</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Barrier Below</div>
                        <div class="mt-0.5 font-mono text-sm font-semibold text-slate-900">24,800</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Next Event</div>
                        <div class="mt-0.5 text-sm font-semibold text-slate-900">Call wall at 25,000</div>
                    </div>
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Market Context</div>
                        <div class="mt-0.5 text-sm font-semibold text-slate-900">Closer to support than resistance</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Two-column grid --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">
            {{-- LEFT COL — trader side --}}
            <div class="space-y-6 lg:col-span-2">

                {{-- ② MARKET MATCH (supporting context) --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Market Match</span>
                        <span class="rounded-full bg-slate-50 px-2.5 py-0.5 text-[11px] font-medium text-slate-600 ring-1 ring-slate-200">Trending</span>
                    </div>
                    <div class="mt-4 flex items-center gap-5">
                        <div class="relative h-20 w-20 flex-none lg:h-24 lg:w-24">
                            <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90">
                                <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" class="text-slate-100" />
                                <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" stroke-linecap="round" class="text-emerald-500" stroke-dasharray="263.894" stroke-dashoffset="52.779" />
                            </svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center">
                                <span class="text-xl font-bold leading-none text-emerald-600 lg:text-2xl">80</span>
                                <span class="mt-0.5 text-[9px] font-medium uppercase tracking-wider text-slate-400">/100</span>
                            </div>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm leading-snug text-slate-600">
                                Your record across <span class="font-semibold text-slate-900">84</span> trades in trending conditions.
                            </p>
                            <div class="mt-2 flex flex-wrap gap-2 text-xs">
                                <span class="rounded-lg bg-slate-50 px-2 py-1 font-medium text-slate-700 ring-1 ring-slate-200">68% win</span>
                                <span class="rounded-lg bg-slate-50 px-2 py-1 font-medium text-slate-700 ring-1 ring-slate-200">+1.84R avg</span>
                            </div>
                        </div>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3">
                        <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Today's environment</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-900">Trending</div>
                        </div>
                        <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Your record here</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-900">
                                <span class="text-emerald-600">42</span> long ·
                                <span class="text-rose-600">18</span> short
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ③ YOUR EDGE --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Your edge here</span>
                        <span class="text-[11px] text-slate-400">trending</span>
                    </div>
                    <p class="mt-1 text-xs leading-relaxed text-slate-500">Your record trading NIFTY in trending conditions.</p>
                    <div class="mt-4 space-y-3">
                        <div class="flex items-center gap-3">
                            <span class="flex w-16 flex-none items-center gap-1.5 text-sm font-medium text-slate-700">
                                <span class="h-2 w-2 rounded-full bg-emerald-500"></span> Long
                            </span>
                            <span class="w-14 flex-none font-mono text-sm font-semibold text-emerald-600">+2.14R</span>
                            <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full bg-emerald-400" style="width:72%"></div>
                            </div>
                            <span class="w-16 flex-none text-right text-xs text-slate-400">42 trades</span>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="flex w-16 flex-none items-center gap-1.5 text-sm font-medium text-slate-700">
                                <span class="h-2 w-2 rounded-full bg-rose-500"></span> Short
                            </span>
                            <span class="w-14 flex-none font-mono text-sm font-semibold text-rose-600">−0.42R</span>
                            <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full bg-rose-400" style="width:29%"></div>
                            </div>
                            <span class="w-16 flex-none text-right text-xs text-slate-400">18 trades</span>
                        </div>
                    </div>
                </div>

                {{-- ④ WORTH WATCHING --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Worth watching now</div>
                    <ul class="mt-3 divide-y divide-slate-100">
                        <li class="flex items-center justify-between gap-2 py-2.5 first:pt-0">
                            <span class="flex items-center gap-2 text-sm font-medium text-slate-800">
                                <span class="h-2 w-2 rounded-full bg-emerald-500"></span> Pullback Continuation
                            </span>
                            <span class="flex items-center gap-2">
                                <span class="text-xs text-slate-400">Bullish</span>
                                <span class="rounded-md bg-emerald-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700 ring-1 ring-emerald-200">High</span>
                            </span>
                        </li>
                        <li class="flex items-center justify-between gap-2 py-2.5">
                            <span class="flex items-center gap-2 text-sm font-medium text-slate-800">
                                <span class="h-2 w-2 rounded-full bg-rose-500"></span> Breakdown Test
                            </span>
                            <span class="flex items-center gap-2">
                                <span class="text-xs text-slate-400">Bearish</span>
                                <span class="rounded-md bg-sky-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-sky-700 ring-1 ring-sky-200">Medium</span>
                            </span>
                        </li>
                        <li class="flex items-center justify-between gap-2 py-2.5 last:pb-0">
                            <span class="flex items-center gap-2 text-sm font-medium text-slate-800">
                                <span class="h-2 w-2 rounded-full bg-slate-400"></span> Range Expansion
                            </span>
                            <span class="flex items-center gap-2">
                                <span class="text-xs text-slate-400">Neutral</span>
                                <span class="rounded-md bg-slate-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-slate-500 ring-1 ring-slate-200">Low</span>
                            </span>
                        </li>
                    </ul>
                </div>
            </div>

            {{-- RIGHT COL — market side --}}
            <div class="space-y-6">

                {{-- ⑤ MARKET DETAILS --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Market Details</span>
                        <span class="text-[11px] text-slate-400">as of 15:30</span>
                    </div>
                    <div class="mt-2 text-sm font-semibold text-slate-900">Range-bound with put support building</div>
                    <p class="mt-1 text-xs leading-relaxed text-slate-500">NIFTY consolidating near 24,850 after the morning surge. Put OI accumulating at 24,800 suggesting support. Call wall at 25,000 capping upside for now.</p>

                    {{-- Barrier ladder --}}
                    <div class="mt-4 space-y-1.5">
                        <div class="flex items-center justify-between rounded-xl border border-rose-100 bg-rose-50/70 px-3 py-2">
                            <span class="flex items-center gap-2 text-xs font-medium text-rose-600"><span class="h-1.5 w-1.5 rounded-full bg-rose-400"></span> Call wall</span>
                            <span class="font-mono text-sm font-semibold text-slate-800">25,000</span>
                        </div>
                        <div class="flex items-center justify-between rounded-xl bg-slate-900 px-3 py-2.5 shadow-sm">
                            <span class="text-xs font-semibold uppercase tracking-wide text-slate-400">Price</span>
                            <span class="font-mono text-base font-bold text-white">24,853.50</span>
                        </div>
                        <div class="flex items-center justify-between rounded-xl border border-emerald-100 bg-emerald-50/70 px-3 py-2">
                            <span class="flex items-center gap-2 text-xs font-medium text-emerald-600"><span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span> Put wall</span>
                            <span class="font-mono text-sm font-semibold text-slate-800">24,800</span>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3 text-xs">
                        <span class="rounded-lg bg-slate-50 px-2.5 py-1 text-slate-600">Max pain <span class="font-semibold text-slate-800">24,750</span></span>
                        <span class="rounded-lg bg-slate-50 px-2.5 py-1 text-slate-600">PCR <span class="font-semibold text-slate-800">0.92</span></span>
                        <span class="rounded-lg bg-slate-50 px-2.5 py-1 text-slate-600">OI change <span class="font-semibold text-emerald-600">+342K</span></span>
                    </div>

                    <div class="mt-3 flex items-center gap-2 rounded-lg bg-slate-50 px-2.5 py-1.5 text-[11px] text-slate-600">
                        <span class="font-medium text-slate-700">Call wall distance:</span> 146 pts above ·
                        <span class="font-medium text-slate-700">Put wall distance:</span> 54 pts below
                    </div>
                </div>

                {{-- ⑥ WHAT CHANGED --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">What changed</span>
                        <span class="text-[11px] text-slate-400">as of 15:30</span>
                    </div>
                    <div class="mt-3 space-y-0">
                        <div class="flex gap-3 py-2.5">
                            <span class="mt-0.5 flex-none font-mono text-xs font-semibold text-slate-400">15:00</span>
                            <p class="text-xs leading-relaxed text-slate-600">Call wall shifted from 24,950 to 25,000</p>
                        </div>
                        <div class="flex gap-3 border-t border-slate-100 py-2.5">
                            <span class="mt-0.5 flex-none font-mono text-xs font-semibold text-slate-400">14:15</span>
                            <p class="text-xs leading-relaxed text-slate-600">Put OI added at 24,800 — support base widening</p>
                        </div>
                        <div class="flex gap-3 border-t border-slate-100 py-2.5">
                            <span class="mt-0.5 flex-none font-mono text-xs font-semibold text-slate-400">12:30</span>
                            <p class="text-xs leading-relaxed text-slate-600">PCR increased from 0.78 to 0.92 — put bias strengthening</p>
                        </div>
                        <div class="flex gap-3 border-t border-slate-100 py-2.5">
                            <span class="mt-0.5 flex-none font-mono text-xs font-semibold text-slate-400">10:45</span>
                            <p class="text-xs leading-relaxed text-slate-600">Price accepted above VWAP — intraday trend established</p>
                        </div>
                        <div class="flex gap-3 border-t border-slate-100 py-2.5">
                            <span class="mt-0.5 flex-none font-mono text-xs font-semibold text-slate-400">09:45</span>
                            <p class="text-xs leading-relaxed text-slate-600">New liquidity formed above 24,750 — opening range breakout</p>
                        </div>
                    </div>
                    <div class="mt-2 pt-2 text-right">
                        <a href="{{ route('oi-terminal.replay') }}" class="text-xs font-medium text-primary-600 hover:text-primary-700">View full timeline ›</a>
                    </div>
                </div>
            </div>
        </div>

        {{-- DRILLDOWNS --}}
        <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
            <a href="{{ route('oi-terminal') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">OI terminal ›</a>
            <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">Market watch ›</a>
            <a href="{{ route('oi-terminal.replay') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">Full timeline replay ›</a>
        </div>
    </div>
</x-app-layout>
