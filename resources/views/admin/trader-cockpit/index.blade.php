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
                    {{-- Instrument picker — navigates to ?symbol=<SYMBOL>; the composer drives all engines off it. --}}
                    <select onchange="window.location.search = '?symbol=' + this.value"
                            class="appearance-none rounded-xl border border-slate-200 bg-white pl-4 pr-10 py-2.5 text-sm font-semibold text-slate-900 shadow-sm focus:border-primary-400 focus:outline-none focus:ring-2 focus:ring-primary-100 cursor-pointer">
                        @foreach ($cockpitInstruments as $symbol => $label)
                            <option value="{{ $symbol }}" @selected($symbol === $cockpitSymbol)>{{ $label }}</option>
                        @endforeach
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
            {{-- Symbol + live spot / future / intraday change --}}
            <div class="flex items-center gap-3"
                 x-data="cockpitQuote(@js(route('trader-cockpit.quote', ['symbol' => $cockpitSymbol])), @js(['spot' => $cockpitSpot ?? null, 'future' => $cockpitFuture ?? null, 'change' => $cockpitChange ?? null, 'pct' => $cockpitChangePct ?? null]))"
                 x-init="start()">
                <span class="text-lg font-bold tracking-tight text-slate-900">{{ $cockpitSymbol }}</span>
                <div class="flex items-baseline gap-1.5">
                    <span class="text-[9px] font-semibold uppercase tracking-wider text-slate-400">Spot</span>
                    <span class="font-mono text-base font-bold text-slate-900" x-text="fmt(spot)"></span>
                    <span class="text-xs font-semibold" :class="chgClass" x-show="change !== null" x-cloak
                          x-text="sign + fmt(change) + ' (' + sign + fmt(pct) + '%)'"></span>
                </div>
                <button type="button" x-show="future !== null" x-cloak
                        onclick="window.dispatchEvent(new CustomEvent('open-futures-curve'))"
                        class="flex items-baseline gap-1.5 rounded px-1 transition hover:bg-slate-100"
                        title="View all futures & basis">
                    <span class="text-[9px] font-semibold uppercase tracking-wider text-slate-400">Fut</span>
                    <span class="font-mono text-sm font-semibold text-slate-700" x-text="fmt(future)"></span>
                    @if (! empty($cockpitFutureExpiry))
                        <span class="text-[10px] font-medium text-slate-400">· {{ $cockpitFutureExpiry }}</span>
                    @endif
                    <svg class="h-3 w-3 self-center text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                </button>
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

            {{-- Header + Score --}}
            <div class="flex flex-wrap items-start justify-between gap-4">
                {{-- Opportunity Name + Thesis — sourced from the Opportunity Engine (OE-1) --}}
                <div>
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                        <span class="text-xs font-semibold uppercase tracking-[0.14em] text-primary-600">Current Opportunity</span>
                        @if (! empty($cockpitAsOf))
                            <span class="text-[10px] font-medium text-slate-400">As of {{ $cockpitAsOf }}</span>
                        @endif
                    </div>
                    <h2 class="mt-1 text-xl font-bold tracking-tight text-slate-900">{{ $opportunityName }}</h2>
                    @if (! empty($opportunityThesis))
                        <p class="mt-1 max-w-md text-sm leading-snug text-slate-500">{{ $opportunityThesis }}</p>
                    @endif
                </div>
                {{-- Confidence — sourced from the Market State Engine (MSE-1A) --}}
                @php
                    $tierClasses = match ($marketStateTier ?? '—') {
                        'High'   => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
                        'Medium' => 'bg-amber-50 text-amber-700 ring-amber-200',
                        'Low'    => 'bg-slate-100 text-slate-600 ring-slate-200',
                        default  => 'bg-slate-50 text-slate-400 ring-slate-200',
                    };
                @endphp
                <div class="flex items-baseline gap-2">
                    <span class="text-2xl font-bold leading-none text-primary-700">{{ $marketStateScore !== null ? number_format($marketStateScore, 1) : '—' }}</span>
                    <span class="text-sm font-semibold text-slate-400">/10</span>
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ring-1 {{ $tierClasses }}">{{ $marketStateTier ?? '—' }}@if (! empty($marketStatePercent)) · {{ $marketStatePercent }}%@endif</span>
                </div>
            </div>

            {{-- Body: Evidence + Contributors side by side --}}
            <div class="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-3">
                {{-- Evidence — the Opportunity Engine's factual observations (OE-1) --}}
                <div class="lg:col-span-2">
                    <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-500">Evidence</div>
                    <ul class="mt-1.5 space-y-1">
                        @forelse ($opportunityEvidence ?? [] as $evidenceLine)
                            <li class="flex items-center gap-2 text-sm text-slate-700">
                                <span class="h-1.5 w-1.5 flex-none rounded-full bg-primary-400"></span>
                                {{ $evidenceLine }}
                            </li>
                        @empty
                            <li class="text-sm text-slate-400">Not enough data yet</li>
                        @endforelse
                    </ul>
                </div>
                {{-- Contributors — the Market State Engine's own evidence (MSE-1A) --}}
                <div class="text-right">
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Contributors</div>
                    <div class="mt-1.5 space-y-1">
                        @forelse ($marketStateContributors ?? [] as $contributor)
                            <div class="text-xs text-slate-600">{{ $contributor }}</div>
                        @empty
                            <div class="text-xs text-slate-400">Not enough data yet</div>
                        @endforelse
                    </div>
                </div>
            </div>

            {{-- Setup Lifecycle Bar --}}
            <div class="mt-4 rounded-lg border border-slate-200 bg-slate-50/50 px-4 py-2.5">
                <div class="flex items-center gap-0">
                    @php
                        // Setup Lifecycle — current stage from the Opportunity Engine (OE-1);
                        // empty string when there is no active opportunity (all nodes stay neutral).
                        $steps = ['Forming', 'Confirmed', 'Active', 'Expiring', 'Invalidated'];
                        $current = $opportunityStage ?? '';
                    @endphp
                    @foreach ($steps as $step)
                        @php
                            $isCurrent = $step === $current;
                            $isPast = array_search($step, $steps) < array_search($current, $steps);
                        @endphp
                        <div class="flex flex-col items-center gap-1">
                            <span @class([
                                'h-3 w-3 rounded-full',
                                'bg-primary-500 ring-4 ring-primary-100' => $isCurrent,
                                'bg-primary-300' => $isPast,
                                'bg-slate-300' => ! $isCurrent && ! $isPast,
                            ])></span>
                            <span @class([
                                'text-[11px] font-semibold uppercase tracking-wider whitespace-nowrap',
                                'text-primary-700' => $isCurrent,
                                'text-primary-500' => $isPast,
                                'text-slate-400' => ! $isCurrent && ! $isPast,
                            ])>{{ $step }}</span>
                        </div>
                        @if (! $loop->last)
                            <div @class([
                                'mx-2 h-0.5 flex-1 rounded-full',
                                'bg-primary-300' => $isPast,
                                'bg-slate-200' => ! $isPast,
                            ])></div>
                        @endif
                    @endforeach
                </div>
            </div>

            {{-- Pattern metadata bar --}}
            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500">
                {{-- Pattern + Reliability — Opportunity Engine (OE-1); Reliability is the trader's own record --}}
                <span>Pattern: <span class="font-semibold text-slate-700">{{ $opportunityPattern }}</span></span>
                <span class="text-slate-300">·</span>
                <span>Reliability: <span class="font-semibold text-slate-700">{{ $opportunityReliability }}</span></span>
                <span class="text-slate-300">·</span>
                <span>Environment: <span class="font-semibold text-slate-700">{{ $marketStateLabel }}</span>@if (! empty($marketStateConfidence)) <span class="text-slate-400">· {{ $marketStateConfidence }}</span>@endif</span>
            </div>

            {{-- Bottom row: What To Watch + Liquidity Map side by side --}}
            <div class="mt-5 border-t border-primary-100 pt-4">
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {{-- What To Watch — Barriers / Next Thing To Watch / Market Context (LE-1A) --}}
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-primary-600">What To Watch</div>
                        <div class="mt-2 grid grid-cols-2 gap-3">
                            <div>
                                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Barrier Above</div>
                                <div class="mt-0.5 font-mono text-sm font-semibold text-slate-900">{{ $liquidityBarrierAbove['price'] }}</div>
                                @if (! empty($liquidityBarrierAbove['whySignificant']))
                                    <ul class="mt-1 space-y-0.5">
                                        @foreach ($liquidityBarrierAbove['whySignificant'] as $why)
                                            <li class="text-[11px] leading-snug text-slate-500">• {{ $why }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            <div>
                                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Barrier Below</div>
                                <div class="mt-0.5 font-mono text-sm font-semibold text-slate-900">{{ $liquidityBarrierBelow['price'] }}</div>
                                @if (! empty($liquidityBarrierBelow['whySignificant']))
                                    <ul class="mt-1 space-y-0.5">
                                        @foreach ($liquidityBarrierBelow['whySignificant'] as $why)
                                            <li class="text-[11px] leading-snug text-slate-500">• {{ $why }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            <div>
                                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Next Thing To Watch</div>
                                <div class="mt-0.5 text-sm font-semibold text-slate-900">{{ $liquidityNextEvent }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Market Context</div>
                                <div class="mt-0.5 text-sm font-semibold text-slate-900">{{ $liquidityMarketContext }}</div>
                            </div>
                        </div>
                    </div>

                    {{-- Liquidity Map — rendered from LiquidityMap rows (LE-1A) --}}
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-primary-600">Liquidity Map</div>
                            <button type="button"
                                    onclick="window.dispatchEvent(new CustomEvent('open-liquidity-chart'))"
                                    class="text-[10px] font-semibold text-primary-600 hover:text-primary-700">View on chart ›</button>
                        </div>
                        <div class="mt-2 space-y-1">
                            @forelse ($liquidityMap as $row)
                                @if ($row['marker'])
                                    {{-- Current Price line --}}
                                    <div class="flex items-center gap-2 py-0.5">
                                        <span class="h-px flex-1 bg-slate-300"></span>
                                        <span class="w-14 flex-none text-right font-mono text-xs font-bold text-slate-900">{{ $row['price'] }}</span>
                                        <span class="w-12 flex-none text-right text-[10px] font-semibold text-slate-500">Price</span>
                                    </div>
                                @else
                                    @php
                                        $barClass = $row['swept']
                                            ? 'bg-slate-300'
                                            : match ($row['side']) { 'above' => 'bg-rose-200', 'below' => 'bg-emerald-200', default => 'bg-amber-300' };
                                        $roleClass = $row['swept']
                                            ? 'text-slate-400 line-through'
                                            : match ($row['side']) { 'above' => 'text-rose-600', 'below' => 'text-emerald-600', default => 'text-amber-600' };
                                        $priceClass = $row['swept'] ? 'text-slate-400 line-through' : 'text-slate-800';
                                    @endphp
                                    <div class="flex cursor-pointer items-center gap-2 rounded hover:bg-slate-50"
                                         onclick="window.dispatchEvent(new CustomEvent('open-liquidity-chart', { detail: { focus: {{ (float) str_replace(',', '', $row['price']) }} } }))">
                                        <div class="h-1.5 flex-1 rounded-full {{ $barClass }}" style="width:{{ max(8, $row['width']) }}%"></div>
                                        <span class="w-14 flex-none text-right font-mono text-xs font-semibold {{ $priceClass }}">{{ $row['price'] }}</span>
                                        <span class="w-12 flex-none text-right text-[10px] font-semibold {{ $roleClass }}">{{ $row['role'] }}</span>
                                    </div>
                                @endif
                            @empty
                                <div class="text-xs text-slate-400">No significant liquidity nearby</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- ═══ 1.5 · POSITION COACH (Card 5) — operational, post-entry ═══ --}}
        {{-- Stance: a senior trader sitting next to you. Context, never orders. --}}
        {{-- No Exit / Book / Hold / Add / Trim buttons — that would make us a signal service. --}}
        @php
            $hasPosition = true; // dummy toggle — flip to false to preview empty state
        @endphp

        @if ($hasPosition)
        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">

            {{-- Header strip --}}
            <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-6 py-3">
                <span class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Position Coach</span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-50 px-2.5 py-0.5 text-[10px] font-medium text-slate-500 ring-1 ring-slate-200">
                    Context, not orders
                </span>
            </div>

            {{-- Position identity bar --}}
            <div class="flex flex-wrap items-center justify-between gap-4 bg-slate-900 px-6 py-3.5">
                <div class="flex items-center gap-3">
                    <span class="text-base font-bold tracking-tight text-white">NIFTY</span>
                    <span class="rounded-md bg-emerald-500/15 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-300 ring-1 ring-emerald-400/30">Long</span>
                </div>
                <div class="flex items-center gap-6">
                    <div class="text-right">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Entry</div>
                        <div class="font-mono text-sm font-semibold text-slate-200">24,840</div>
                    </div>
                    <div class="text-right">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Current</div>
                        <div class="font-mono text-sm font-semibold text-white">24,853</div>
                    </div>
                    <div class="text-right">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">P&L</div>
                        <div class="font-mono text-sm font-bold text-emerald-400">+13 pts</div>
                    </div>
                </div>
            </div>

            <div class="p-6">
                {{-- Section 1 — Position Health (the anchor) --}}
                <div class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
                    <span class="flex h-9 w-9 flex-none items-center justify-center rounded-full bg-emerald-500/15 text-emerald-600">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    </span>
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-emerald-700">Position Health</div>
                        <div class="text-lg font-bold leading-tight text-emerald-700">Healthy</div>
                    </div>
                </div>

                <div class="mt-5 grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {{-- Section 2 — Why --}}
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-400">Why</div>
                        <ul class="mt-2 space-y-1.5">
                            @foreach (['Support still holding', 'Opportunity remains active', 'Liquidity remains above', 'Structure intact'] as $reason)
                                <li class="flex items-start gap-2 text-sm text-slate-700">
                                    <span class="mt-0.5 flex-none text-emerald-500">✓</span>
                                    <span>{{ $reason }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    {{-- Section 3 — Since Entry --}}
                    <div>
                        <div class="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-400">Since Entry</div>
                        <ul class="mt-2 space-y-1.5">
                            @foreach (['Support tested once', 'Buyers defended', 'Target liquidity unchanged'] as $change)
                                <li class="flex items-start gap-2 text-sm text-slate-600">
                                    <span class="mt-1.5 h-1.5 w-1.5 flex-none rounded-full bg-slate-300"></span>
                                    <span>{{ $change }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>

                {{-- Next Thing To Watch — context bridge (not advice, not exit) --}}
                <div class="mt-5 rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-semibold uppercase tracking-[0.14em] text-slate-400">Next Thing To Watch</span>
                        <span class="font-mono text-sm font-semibold text-slate-900">25,000 liquidity</span>
                    </div>
                    <div class="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div class="flex items-start gap-2 rounded-lg bg-emerald-50/60 px-3 py-2">
                            <span class="mt-0.5 flex-none text-emerald-500">▲</span>
                            <div class="text-xs leading-relaxed text-slate-600">
                                <span class="font-semibold text-emerald-700">If accepted</span><br>Position health improves
                            </div>
                        </div>
                        <div class="flex items-start gap-2 rounded-lg bg-amber-50/60 px-3 py-2">
                            <span class="mt-0.5 flex-none text-amber-500">▼</span>
                            <div class="text-xs leading-relaxed text-slate-600">
                                <span class="font-semibold text-amber-700">If rejected</span><br>Risk state may increase
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Section 5 — Risk State --}}
                <div class="mt-5 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border border-slate-100 bg-slate-50/60 px-4 py-2.5">
                    <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Risk State</span>
                    <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700 ring-1 ring-emerald-200">Normal</span>
                    <span class="text-xs text-slate-500">Support continues to hold below price.</span>
                </div>

                {{-- Section 4 — Today's Reminder (personal) --}}
                <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50/50 px-4 py-3">
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-amber-700">Today's Reminder</div>
                    <p class="mt-1 text-sm leading-relaxed text-amber-800">You perform best when waiting for confirmation. Avoid managing this position based on small pullbacks.</p>
                </div>
            </div>
        </div>
        @else
        {{-- Empty state — before any position exists --}}
        <div class="rounded-2xl border border-dashed border-slate-200 bg-white p-8 text-center shadow-sm">
            <div class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-400">Position Coach</div>
            <div class="mx-auto mt-3 flex h-10 w-10 items-center justify-center rounded-full bg-slate-50 text-slate-300 ring-1 ring-slate-200">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-6a3 3 0 016 0v6m-9 4h12"/></svg>
            </div>
            <p class="mt-3 text-sm font-medium text-slate-600">No active position.</p>
            <p class="mx-auto mt-1 max-w-xs text-xs leading-relaxed text-slate-400">When you open a trade, position health and coaching will appear here.</p>
        </div>
        @endif

        {{-- ═══ Cards: Setup Journey + Your Edge Here ═══ --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">

        <div class="rounded-2xl border border-primary-200 bg-white p-6 shadow-sm">
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold uppercase tracking-[0.14em] text-primary-600">Setup Journey</span>
                <span class="text-[11px] text-slate-400">as of 15:30</span>
            </div>
            <div class="mt-4 space-y-0">
                {{-- Forming --}}
                <div class="flex gap-4 py-2.5">
                    <div class="flex flex-col items-center gap-1.5">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-[10px] font-bold uppercase tracking-wider text-slate-500">F</span>
                        <span class="h-full w-px bg-slate-200"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Forming · 09:45</span>
                        <div class="mt-1 flex items-start gap-2">
                            <span class="mt-0.5 text-sm font-semibold text-emerald-600">✓</span>
                            <div>
                                <div class="text-sm font-medium text-slate-800">Breakout above 24,750</div>
                                <div class="mt-0.5 text-xs text-slate-500">Result: Liquidity appeared above price</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="flex gap-4 pb-2.5">
                    <div class="flex flex-col items-center gap-1.5">
                        <span class="invisible flex h-6 w-6 items-center justify-center rounded-full bg-slate-100 text-[10px] font-bold uppercase tracking-wider text-slate-500">F</span>
                        <span class="h-full w-px bg-slate-200"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Forming · 10:45</span>
                        <div class="mt-1 flex items-start gap-2">
                            <span class="mt-0.5 text-sm font-semibold text-emerald-600">✓</span>
                            <div>
                                <div class="text-sm font-medium text-slate-800">Trend established</div>
                                <div class="mt-0.5 text-xs text-slate-500">Result: Pullback opportunity became possible</div>
                            </div>
                        </div>
                    </div>
                </div>
                {{-- Confirmed --}}
                <div class="flex gap-4 py-2.5 border-t border-slate-100">
                    <div class="flex flex-col items-center gap-1.5">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-amber-100 text-[10px] font-bold uppercase tracking-wider text-amber-700">C</span>
                        <span class="h-full w-px bg-slate-200"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Confirmed · 12:30</span>
                        <div class="mt-1 flex items-start gap-2">
                            <span class="mt-0.5 text-sm font-semibold text-emerald-600">✓</span>
                            <div>
                                <div class="text-sm font-medium text-slate-800">Support building at 24,800</div>
                                <div class="mt-0.5 text-xs text-slate-500">Result: Pullback zone confirmed</div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="flex gap-4 pb-2.5">
                    <div class="flex flex-col items-center gap-1.5">
                        <span class="invisible flex h-6 w-6 items-center justify-center rounded-full bg-amber-100 text-[10px] font-bold uppercase tracking-wider text-amber-700">C</span>
                        <span class="h-full w-px bg-slate-200"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Confirmed · 14:15</span>
                        <div class="mt-1 flex items-start gap-2">
                            <span class="mt-0.5 text-sm font-semibold text-emerald-600">✓</span>
                            <div>
                                <div class="text-sm font-medium text-slate-800">Support held at 24,800</div>
                                <div class="mt-0.5 text-xs text-slate-500">Result: Pullback complete, entry ready</div>
                            </div>
                        </div>
                    </div>
                </div>
                {{-- Active (emphasized) --}}
                <div class="-mx-6 -mb-6 mt-2 rounded-b-2xl border-t-2 border-primary-200 bg-gradient-to-r from-primary-50/80 via-white to-white px-6 pb-6 pt-4">
                    <div class="flex items-start gap-4">
                        <span class="flex h-8 w-8 flex-none items-center justify-center rounded-full bg-primary-500 text-xs font-bold uppercase tracking-wider text-white shadow-sm">A</span>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-3">
                                <span class="rounded-full bg-primary-100 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-primary-700 ring-1 ring-primary-200">Active Now</span>
                                <span class="text-[10px] font-semibold text-slate-400">as of 15:00</span>
                            </div>
                            <div class="mt-2 text-base font-semibold text-slate-900">Target liquidity moved to 25,000</div>
                            <div class="mt-2 space-y-1.5 text-sm leading-relaxed text-slate-600">
                                <p><span class="font-semibold text-slate-700">Current Status:</span> Support continues to hold at 24,800.</p>
                                <p><span class="font-semibold text-slate-700">Next thing to watch:</span> Acceptance or rejection near 25,000.</p>
                            </div>
                            <div class="mt-3">
                                <a href="{{ route('oi-terminal.replay') }}" class="inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:text-primary-700">View full timeline ›</a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Your Edge Here</div>
            <p class="mt-3 text-sm leading-relaxed text-slate-700">You have historically performed well in trend continuation environments.</p>
            <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-100 bg-slate-50/50 p-3">
                <div class="text-center">
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-emerald-600">With Trend</div>
                    <div class="mt-1 font-mono text-lg font-bold text-emerald-600">+2.1R</div>
                    <div class="text-[11px] text-slate-500">42 trades</div>
                </div>
                <div class="text-center">
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-rose-600">Against Trend</div>
                    <div class="mt-1 font-mono text-lg font-bold text-rose-600">-0.4R</div>
                    <div class="text-[11px] text-slate-500">18 trades</div>
                </div>
            </div>
            <div class="mt-4 grid grid-cols-3 gap-2 rounded-xl border border-slate-100 bg-slate-50/50 px-3 py-2.5 text-xs">
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Environment</div>
                    <div class="mt-0.5 flex items-center gap-1.5">
                        <span class="font-semibold text-slate-800">Trending</span>
                        <span class="rounded-full bg-emerald-50 px-1.5 py-0.5 text-[9px] font-bold text-emerald-700 ring-1 ring-emerald-200">✓ Strong</span>
                    </div>
                </div>
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Setup</div>
                    <div class="mt-0.5 flex items-center gap-1.5">
                        <span class="font-semibold text-slate-800">Pullback Cont.</span>
                        <span class="rounded-full bg-emerald-50 px-1.5 py-0.5 text-[9px] font-bold text-emerald-700 ring-1 ring-emerald-200">✓ Strong</span>
                    </div>
                </div>
                <div>
                    <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Market</div>
                    <div class="mt-0.5 flex items-center gap-1.5">
                        <span class="font-semibold text-slate-800">NIFTY</span>
                        <span class="rounded-full bg-emerald-50 px-1.5 py-0.5 text-[9px] font-bold text-emerald-700 ring-1 ring-emerald-200">✓ Proven</span>
                    </div>
                </div>
            </div>
            <div class="mt-4">
                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">This Setup</div>
                <div class="mt-1 text-sm font-semibold text-slate-900">Pullback Continuation</div>
                <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                    <span>71% win</span>
                    <span class="text-slate-300">·</span>
                    <span>84 trades</span>
                    <span class="text-slate-300">·</span>
                    <span>+1.8R avg</span>
                    <span class="text-slate-300">·</span>
                    <span>Last seen 3 days ago</span>
                </div>
            </div>
            <div class="mt-4 border-t border-slate-100 pt-3">
                <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">What Works For You</div>
                <div class="mt-2 space-y-2 text-xs leading-relaxed">
                    <p class="text-slate-700">When you <span class="font-semibold text-emerald-600">wait for support confirmation</span>, your average outcome improves from <span class="font-semibold text-slate-800">+0.6R</span> to <span class="font-semibold text-slate-800">+1.8R</span>.</p>
                    <p class="text-slate-700">When you <span class="font-semibold text-amber-600">enter before confirmation</span>, your win rate drops from <span class="font-semibold text-slate-800">71%</span> to <span class="font-semibold text-slate-800">48%</span>.</p>
                </div>
            </div>
            <div class="mt-4 flex items-center justify-between rounded-lg bg-primary-50 px-3 py-2">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-primary-700">Edge Confidence</span>
                <span class="flex items-center gap-2">
                    <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700 ring-1 ring-emerald-200">High</span>
                    <span class="text-[11px] text-primary-600">84 samples</span>
                </span>
            </div>
            <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50/50 px-3 py-2">
                <div class="text-[10px] font-semibold uppercase tracking-wider text-amber-700">Today's Reminder</div>
                <p class="mt-1 text-xs leading-relaxed text-amber-800">Wait for support confirmation. Historically this improves your results by <span class="font-semibold">+1.2R</span> compared with early entries.</p>
            </div>
        </div>
        </div>

        {{-- ═══ Other Opportunities ═══ --}}
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between gap-2">
                <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Other Opportunities</span>
                <span class="text-[10px] text-slate-400">What else is developing right now</span>
            </div>
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">

                {{-- Opportunity #1 --}}
                <div class="rounded-xl border border-slate-100 bg-slate-50/50 p-3.5">
                    <span class="text-sm font-semibold text-slate-900">Breakdown Test</span>
                    <div class="mt-2.5">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Opportunity Strength</div>
                        <div class="mt-0.5 flex items-baseline gap-1">
                            <span class="text-lg font-bold text-slate-900">6.4</span>
                            <span class="text-[10px] text-slate-400">/ 10</span>
                        </div>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">Last Seen: <span class="font-medium text-slate-700">2 days ago</span></div>
                    <div class="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Your Edge</div>
                        <div class="mt-0.5 flex items-baseline gap-2">
                            <span class="text-sm font-bold text-rose-600">Weak</span>
                            <span class="text-[10px] text-slate-400">·</span>
                            <span class="text-xs text-slate-500">Historical Outcome: <span class="font-semibold text-slate-700">-0.7R</span></span>
                        </div>
                    </div>
                    <div class="mt-2 flex items-center gap-2 text-xs">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Readiness</span>
                        <span class="font-mono text-sm font-bold text-emerald-600">70%</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        <span class="text-slate-400">Needs:</span>
                        <span class="inline-flex items-center gap-1"><span class="h-3 w-3 flex-none rounded border border-slate-300 bg-white"></span> Support break</span>
                    </div>
                    <div class="mt-1.5 text-xs text-emerald-700">Next Confirmation: <span class="font-medium">Support must fail.</span></div>
                    <div class="mt-2.5 space-y-0.5 text-xs text-slate-500">
                        <p>Support weakening.</p>
                        <p>Liquidity building below.</p>
                    </div>
                </div>

                {{-- Opportunity #2 --}}
                <div class="rounded-xl border border-slate-100 bg-slate-50/50 p-3.5">
                    <span class="text-sm font-semibold text-slate-900">Range Expansion</span>
                    <div class="mt-2.5">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Opportunity Strength</div>
                        <div class="mt-0.5 flex items-baseline gap-1">
                            <span class="text-lg font-bold text-slate-900">5.2</span>
                            <span class="text-[10px] text-slate-400">/ 10</span>
                        </div>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">Last Seen: <span class="font-medium text-slate-700">5 days ago</span></div>
                    <div class="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Your Edge</div>
                        <div class="mt-0.5 flex items-baseline gap-2">
                            <span class="text-sm font-bold text-slate-500">Neutral</span>
                            <span class="text-[10px] text-slate-400">·</span>
                            <span class="text-xs text-slate-500">Historical Outcome: <span class="font-semibold text-slate-700">+0.3R</span></span>
                        </div>
                    </div>
                    <div class="mt-2 flex items-center gap-2 text-xs">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Readiness</span>
                        <span class="font-mono text-sm font-bold text-amber-600">45%</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        <span class="text-slate-400">Needs:</span>
                        <span class="inline-flex items-center gap-1"><span class="h-3 w-3 flex-none rounded border border-slate-300 bg-white"></span> Compression completion</span>
                    </div>
                    <div class="mt-1.5 text-xs text-emerald-700">Next Confirmation: <span class="font-medium">Range compression must complete.</span></div>
                    <div class="mt-2.5 space-y-0.5 text-xs text-slate-500">
                        <p>Compression increasing.</p>
                        <p>Liquidity both sides.</p>
                        <p>No trigger yet.</p>
                    </div>
                </div>

                {{-- Opportunity #3 --}}
                <div class="rounded-xl border border-slate-100 bg-slate-50/50 p-3.5">
                    <span class="text-sm font-semibold text-slate-900">Trend Exhaustion</span>
                    <div class="mt-2.5">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Opportunity Strength</div>
                        <div class="mt-0.5 flex items-baseline gap-1">
                            <span class="text-lg font-bold text-slate-900">3.1</span>
                            <span class="text-[10px] text-slate-400">/ 10</span>
                        </div>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">Last Seen: <span class="font-medium text-slate-700">8 days ago</span></div>
                    <div class="mt-2 rounded-lg border border-slate-200 bg-white px-3 py-2">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Your Edge</div>
                        <div class="mt-0.5 flex items-baseline gap-2">
                            <span class="text-sm font-bold text-emerald-600">Strong</span>
                            <span class="text-[10px] text-slate-400">·</span>
                            <span class="text-xs text-slate-500">Historical Outcome: <span class="font-semibold text-slate-700">+1.2R</span></span>
                        </div>
                    </div>
                    <div class="mt-2 flex items-center gap-2 text-xs">
                        <span class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Readiness</span>
                        <span class="font-mono text-sm font-bold text-slate-500">20%</span>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        <span class="text-slate-400">Needs:</span>
                        <span class="inline-flex items-center gap-1"><span class="h-3 w-3 flex-none rounded border border-slate-300 bg-white"></span> Structural break</span>
                    </div>
                    <div class="mt-1.5 text-xs text-emerald-700">Next Confirmation: <span class="font-medium">Higher low must break.</span></div>
                    <div class="mt-2.5 space-y-0.5 text-xs text-slate-500">
                        <p>Momentum slowing.</p>
                        <p>No structural break yet.</p>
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

            </div>
        </div>

        {{-- DRILLDOWNS --}}
        <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
            <a href="{{ route('oi-terminal') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">OI terminal ›</a>
            <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">Market watch ›</a>
            <a href="{{ route('oi-terminal.replay') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm hover:border-slate-300 hover:text-slate-900">Full timeline replay ›</a>
        </div>

        <style>[x-cloak]{display:none!important}</style>

        {{-- ═══ FUTURES-CURVE MODAL ═══ --}}
        <div x-data="futuresCurveModal(@js(route('trader-cockpit.futures', ['symbol' => $cockpitSymbol])))"
             @open-futures-curve.window="show()"
             x-show="isOpen" x-cloak
             class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-slate-900/50" @click="isOpen = false"></div>
            <div class="relative z-10 w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                    <div class="text-sm font-semibold text-slate-900">{{ $cockpitSymbol }} Futures <span class="font-normal text-slate-400" x-show="spot !== null">· Spot <span x-text="fmt(spot)"></span></span></div>
                    <button @click="isOpen = false" class="text-slate-400 transition hover:text-slate-700">✕</button>
                </div>
                <div class="p-4">
                    <div x-show="loading" class="py-8 text-center text-sm text-slate-400">Loading futures…</div>
                    <div x-show="!loading && !contracts.length" x-cloak class="py-8 text-center text-sm text-slate-400">No futures contracts found.</div>
                    <table x-show="!loading && contracts.length" x-cloak class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-100 text-[10px] font-semibold uppercase tracking-wider text-slate-400">
                                <th class="py-2 text-left">Expiry</th>
                                <th class="py-2 text-right">Price</th>
                                <th class="py-2 text-right">Basis vs Spot</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="c in contracts" :key="c.expiry">
                                <tr class="border-b border-slate-50">
                                    <td class="py-2 font-medium text-slate-800" x-text="c.expiry"></td>
                                    <td class="py-2 text-right font-mono font-semibold text-slate-900" x-text="fmt(c.price)"></td>
                                    <td class="py-2 text-right">
                                        <span class="font-mono font-semibold" :class="basisClass(c)" x-text="basisText(c)"></span>
                                        <span class="ml-1 rounded px-1.5 py-0.5 text-[9px] font-bold uppercase"
                                              :class="c.basis > 0 ? 'bg-emerald-50 text-emerald-700' : (c.basis < 0 ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-500')"
                                              x-text="basisLabel(c)"></span>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="mt-3 text-[11px] leading-relaxed text-slate-400">Premium = contango (future above spot) · Discount = backwardation (future below spot).</p>
                </div>
            </div>
        </div>

        <script>
            function cockpitQuote(url, init) {
                return {
                    url, spot: init.spot, future: init.future, change: init.change, pct: init.pct, timer: null,
                    get sign() { return this.change > 0 ? '+' : (this.change < 0 ? '−' : ''); },
                    get chgClass() { return this.change > 0 ? 'text-emerald-600' : (this.change < 0 ? 'text-rose-600' : 'text-slate-500'); },
                    fmt(n) { return (n === null || n === undefined) ? '—' : Math.abs(Number(n)).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                    start() { this.poll(); this.timer = setInterval(() => this.poll(), 30000); },
                    async poll() {
                        try {
                            const r = await fetch(this.url, { headers: { Accept: 'application/json' } });
                            if (!r.ok) return;
                            const d = await r.json();
                            this.spot = d.spot; this.future = d.future; this.change = d.change; this.pct = d.pctChange;
                        } catch (e) { /* keep last values */ }
                    },
                };
            }

            function futuresCurveModal(url) {
                return {
                    url, isOpen: false, loading: false, loaded: false, spot: null, contracts: [],
                    async show() { this.isOpen = true; if (!this.loaded) await this.load(); },
                    async load() {
                        this.loading = true;
                        try {
                            const r = await fetch(this.url, { headers: { Accept: 'application/json' } });
                            const d = await r.json();
                            this.spot = d.spot; this.contracts = d.contracts || []; this.loaded = true;
                        } catch (e) { this.contracts = []; } finally { this.loading = false; }
                    },
                    fmt(n) { return (n === null || n === undefined) ? '—' : Number(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                    basisText(c) {
                        if (c.basis === null || c.basis === undefined) return '—';
                        const s = c.basis > 0 ? '+' : (c.basis < 0 ? '−' : '');
                        return s + this.fmt(Math.abs(c.basis)) + ' (' + s + Math.abs(c.basisPct) + '%)';
                    },
                    basisClass(c) { return c.basis > 0 ? 'text-emerald-600' : (c.basis < 0 ? 'text-rose-600' : 'text-slate-500'); },
                    basisLabel(c) { return c.basis > 0 ? 'Premium' : (c.basis < 0 ? 'Discount' : 'Flat'); },
                };
            }
        </script>

        {{-- ═══ LIQUIDITY-ON-CHART MODAL (LE) ═══ --}}
        <div x-data="liquidityChartModal(@js(route('trader-cockpit.liquidity', ['symbol' => $cockpitSymbol])), @js($cockpitSymbol))"
             @open-liquidity-chart.window="show($event.detail?.focus ?? null)"
             x-show="isOpen" x-cloak
             class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-slate-900/50" @click="isOpen = false"></div>
            <div class="relative z-10 w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-2xl">
                <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                    <div class="text-sm font-semibold text-slate-900">{{ $cockpitSymbol }} · Liquidity on chart</div>
                    <button @click="isOpen = false" class="text-slate-400 transition hover:text-slate-700">✕</button>
                </div>
                <div class="p-4">
                    <div class="relative">
                        <div x-ref="chart" class="h-[440px] w-full"></div>
                        <div x-show="loading" class="absolute inset-0 flex items-center justify-center text-sm text-slate-400">Loading chart…</div>
                        <div x-show="!loading && !levels.length" x-cloak class="absolute inset-0 flex items-center justify-center text-sm text-slate-400">No chart data available.</div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                        <template x-for="l in levels" :key="l.title">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="h-2 w-2 flex-none rounded-full" :style="`background:${l.color}`"></span>
                                <span class="text-slate-600"><span class="font-semibold text-slate-800" x-text="l.title"></span><span x-show="l.label" x-text="' — ' + l.label"></span></span>
                            </span>
                        </template>
                    </div>
                    <p class="mt-2 text-[11px] leading-relaxed text-slate-400">
                        <span class="font-semibold text-rose-500">▾ SH</span> = swing high (price topped here) ·
                        <span class="font-semibold text-emerald-600">▴ SL</span> = swing low (bottomed here).
                        When a level shows both, price reversed off it from both sides — a stronger level.
                    </p>
                </div>
            </div>
        </div>

        <script src="https://unpkg.com/lightweight-charts@4.1.3/dist/lightweight-charts.standalone.production.js"></script>
        <script>
            function liquidityChartModal(url, symbol) {
                return {
                    isOpen: false, loading: false, loaded: false, chart: null, series: null, levels: [], lines: [], url, symbol,
                    async show(focus = null) {
                        this.isOpen = true;
                        await this.$nextTick();
                        if (!this.chart) this.initChart();
                        if (!this.loaded) await this.loadData();
                        else this.chart.applyOptions({ width: this.$refs.chart.clientWidth });
                        if (focus) this.flash(focus);
                    },
                    initChart() {
                        const el = this.$refs.chart;
                        this.chart = LightweightCharts.createChart(el, {
                            width: el.clientWidth, height: 440,
                            layout: { background: { color: '#ffffff' }, textColor: '#334155', fontSize: 11 },
                            grid: { vertLines: { color: '#f1f5f9' }, horzLines: { color: '#f1f5f9' } },
                            timeScale: { timeVisible: true, secondsVisible: false, borderColor: '#e2e8f0' },
                            rightPriceScale: { borderColor: '#e2e8f0' },
                            crosshair: { mode: 0 },
                        });
                        this.series = this.chart.addCandlestickSeries({
                            upColor: '#10b981', downColor: '#ef4444', borderVisible: false,
                            wickUpColor: '#10b981', wickDownColor: '#ef4444',
                        });
                        window.addEventListener('resize', () => this.chart && this.chart.applyOptions({ width: el.clientWidth }));
                    },
                    async loadData() {
                        this.loading = true;
                        try {
                            const res = await fetch(this.url, { headers: { Accept: 'application/json' } });
                            const data = await res.json();
                            this.series.setData(data.candles || []);
                            // Swing pivots that built the levels — ▼ swing high (topped here), ▲ swing low (bottomed here)
                            const markers = (data.swings || []).map(s => ({
                                time: s.time,
                                position: s.kind === 'high' ? 'aboveBar' : 'belowBar',
                                color: s.kind === 'high' ? '#f43f5e' : '#10b981',
                                shape: s.kind === 'high' ? 'arrowDown' : 'arrowUp',
                                text: s.kind === 'high' ? 'SH' : 'SL',
                            })).sort((a, b) => a.time - b.time);
                            this.series.setMarkers(markers);
                            this.levels = data.levels || [];
                            this.levels.forEach(l => this.lines.push(this.series.createPriceLine({
                                price: l.price, color: l.color, lineWidth: l.width,
                                lineStyle: l.swept ? 2 : 0, axisLabelVisible: true, title: l.title,
                            })));
                            if (data.currentPrice) this.series.createPriceLine({
                                price: data.currentPrice, color: '#64748b', lineWidth: 1,
                                lineStyle: 1, axisLabelVisible: true, title: 'Price',
                            });
                            this.chart.timeScale().fitContent();
                            this.loaded = true;
                        } catch (e) {
                            this.levels = [];
                        } finally {
                            this.loading = false;
                        }
                    },
                    flash(price) {
                        const match = this.levels.findIndex(l => Math.abs(l.price - price) < 0.5);
                        if (match >= 0 && this.lines[match]) {
                            const lp = this.lines[match];
                            lp.applyOptions({ lineWidth: 4 });
                            setTimeout(() => lp.applyOptions({ lineWidth: this.levels[match].width }), 1200);
                        }
                    },
                };
            }
        </script>
    </div>
</x-app-layout>
