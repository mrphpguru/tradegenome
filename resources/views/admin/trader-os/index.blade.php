<x-app-layout>
    @php
        // ── Preview sample data ─────────────────────────────────────────────
        // Hardcoded for product-experience validation only. No engines, no DB.
        // Beats 1 & 2 are frozen (docs/TX-1_BEAT_01_DAY.md, docs/TX-2_BEAT_02_FOCUS.md).
        $session = ['date' => 'Mon 6 Jul 2026', 'time' => '09:14 IST'];

        $day = [
            [
                'symbol'      => 'NIFTY',
                'headline'    => 'Wider-range day · calm · expiry week',
                'provisional' => false,
                'facts' => [
                    ['Range ~1.4× normal', 'wider than the last 2 weeks'],
                    ['Opened outside yesterday’s range', 'usually keeps going'],
                    ['Volatility low', 'fewer sharp reversals'],
                    ['Expiry in 2 days', 'faster premium decay'],
                ],
                'flag' => 'Widest range in 9 days — unlike recent sessions',
                'explain' => [
                    ['Range 1.4×', 'options price a ±118-pt day vs an ~85-pt 20-day average — widest in 9 sessions.'],
                    ['Outside range', 'above yesterday’s high; last 9 such opens continued in 7.'],
                    ['Low volatility', 'India VIX in the calmest ~20% of 3 months.'],
                    ['Expiry', 'decay accelerates; price gravitates to the highest open-interest strikes into the close.'],
                ],
            ],
            [
                'symbol'      => 'NAT GAS',
                'headline'    => 'Quiet open · character forms tonight',
                'provisional' => true,
                'facts' => [
                    ['Flat overnight', 'morning is low-information'],
                    ['EIA Thursday evening', null],
                ],
                'flag' => null,
                'explain' => [
                    ['Provisional', 'the MCX morning re-prices overnight US; character forms in the evening session — the 09:15 read is partial by design.'],
                    ['EIA Thursday 20:00 IST', 'the week’s defining event risk.'],
                ],
            ],
        ];

        $opportunities = [
            ['name' => 'NIFTY Swing', 'state' => 'READY',    'desc' => 'complete', 'badge' => 'NEW',     'age' => '12m'],
            ['name' => 'Nat Gas',     'state' => 'BUILDING', 'desc' => 'forming',  'badge' => 'UPDATED', 'age' => '5m'],
            ['name' => 'NIFTY Scalp', 'state' => 'QUIET',    'desc' => 'absent',   'badge' => null,      'age' => null],
        ];

        $oppExplain = [
            ['NIFTY Swing — READY, NEW (12m)', 'all conditions in place 12 min ago.'],
            ['Nat Gas — BUILDING, UPDATED (5m)', 'progressed 5 min ago; not yet complete.'],
            ['NIFTY Scalp — QUIET', 'absent this session — no change, no badge.'],
        ];

        $stateStyles = [
            'READY'    => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            'BUILDING' => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            'QUIET'    => 'bg-slate-100 text-slate-500 ring-slate-500/15',
        ];
        $badgeStyles = [
            'NEW'     => 'text-emerald-700 bg-emerald-50 ring-emerald-600/20',
            'UPDATED' => 'text-sky-700 bg-sky-50 ring-sky-600/20',
        ];

        $placeholders = [
            ['n' => 3, 'name' => 'Trust',   'q' => 'Why should I believe it?'],
            ['n' => 4, 'name' => 'Trigger', 'q' => 'What am I waiting for?'],
            ['n' => 5, 'name' => 'Self',    'q' => 'Am I ready to execute?'],
        ];
    @endphp

    <div class="mx-auto max-w-3xl">

        {{-- ── Greeting ─────────────────────────────────────────────────── --}}
        <header class="mb-14">
            <div class="flex items-center gap-3">
                <p class="text-xs font-semibold uppercase tracking-[0.15em] text-slate-400">
                    Morning Brief · {{ $session['date'] }} · {{ $session['time'] }}
                </p>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">
                    Preview · sample data
                </span>
            </div>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight text-slate-900">Good morning, Ranjeet.</h1>
            <p class="mt-1.5 text-base text-slate-500">Here’s the day you’re walking into — and where things stand.</p>
        </header>

        {{-- ── Beat 1 · Day ─────────────────────────────────────────────── --}}
        <section class="mb-16">
            <div class="mb-6 flex items-baseline gap-3">
                <span class="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-primary-600 text-xs font-semibold text-white">1</span>
                <h2 class="text-sm font-semibold uppercase tracking-[0.12em] text-slate-500">Day</h2>
                <span class="text-sm text-slate-400">What kind of day?</span>
            </div>

            <div class="space-y-10">
                @foreach ($day as $inst)
                    <div x-data="{ open: false }">
                        <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-400">{{ $inst['symbol'] }}</p>
                        <h3 @class([
                            'mt-1 text-xl font-semibold tracking-tight',
                            'text-slate-900' => ! $inst['provisional'],
                            'text-slate-500' => $inst['provisional'],
                        ])>{{ $inst['headline'] }}</h3>

                        <ul class="mt-4 space-y-2.5">
                            @foreach ($inst['facts'] as $fact)
                                <li class="text-[15px] leading-relaxed text-slate-500">
                                    {{ $fact[0] }}@if ($fact[1]) — <span class="font-medium text-slate-900">{{ $fact[1] }}</span>@endif
                                </li>
                            @endforeach
                        </ul>

                        @if ($inst['flag'])
                            <p class="mt-4 flex items-start gap-2 text-sm font-medium text-amber-700">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-4 w-4 flex-none text-amber-500"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                                {{ $inst['flag'] }}
                            </p>
                        @endif

                        <button type="button" x-on:click="open = !open"
                                class="mt-4 inline-flex items-center gap-1.5 text-xs font-semibold text-primary-600 hover:text-primary-700">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                            <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
                        </button>

                        <div x-show="open" x-collapse x-cloak
                             class="mt-3 border-l-2 border-slate-200 pl-4">
                            <dl class="space-y-2 text-[13px] leading-relaxed text-slate-500">
                                @foreach ($inst['explain'] as $row)
                                    <div>
                                        <dt class="inline font-semibold text-slate-700">{{ $row[0] }}:</dt>
                                        <dd class="inline"> {{ $row[1] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ── Beat 2 · Opportunity Board ───────────────────────────────── --}}
        <section class="mb-16 border-t border-slate-100 pt-12" x-data="{ open: false }">
            <div class="mb-6 flex items-baseline gap-3">
                <span class="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-primary-600 text-xs font-semibold text-white">2</span>
                <h2 class="text-sm font-semibold uppercase tracking-[0.12em] text-slate-500">Opportunity Board</h2>
            </div>

            <ul class="divide-y divide-slate-100">
                @foreach ($opportunities as $opp)
                    <li @class([
                        'flex items-center gap-4 py-4',
                        'opacity-60' => $opp['state'] === 'QUIET',
                    ])>
                        <span class="inline-flex w-[86px] flex-none justify-center rounded-md px-2 py-1 text-[11px] font-semibold uppercase tracking-wide ring-1 ring-inset {{ $stateStyles[$opp['state']] }}">
                            {{ $opp['state'] }}
                        </span>
                        <div class="min-w-0">
                            <p class="text-[15px] font-semibold text-slate-900">{{ $opp['name'] }}</p>
                            <p class="text-sm text-slate-500">{{ $opp['desc'] }}</p>
                        </div>
                        @if ($opp['badge'])
                            <span class="ml-auto inline-flex items-center gap-1 rounded-md px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset {{ $badgeStyles[$opp['badge']] }}">
                                {{ $opp['badge'] }} · {{ $opp['age'] }}
                            </span>
                        @endif
                    </li>
                @endforeach
            </ul>

            <p class="mt-4 text-xs text-slate-400">No badge = nothing changed.</p>

            <button type="button" x-on:click="open = !open"
                    class="mt-4 inline-flex items-center gap-1.5 text-xs font-semibold text-primary-600 hover:text-primary-700">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
            </button>

            <div x-show="open" x-collapse x-cloak class="mt-3 border-l-2 border-slate-200 pl-4">
                <dl class="space-y-2 text-[13px] leading-relaxed text-slate-500">
                    @foreach ($oppExplain as $row)
                        <div>
                            <dt class="inline font-semibold text-slate-700">{{ $row[0] }}:</dt>
                            <dd class="inline"> {{ $row[1] }}</dd>
                        </div>
                    @endforeach
                    <p class="pt-1 italic text-slate-400">Ranked Ready → Building → Quiet. Recency scaled to each strategy’s timeframe, not your last visit. Mechanical, not an opinion.</p>
                </dl>
            </div>
        </section>

        {{-- ── Beats 3–5 · placeholders ─────────────────────────────────── --}}
        <section class="border-t border-slate-100 pt-12">
            <div class="grid gap-4 sm:grid-cols-3">
                @foreach ($placeholders as $p)
                    <div class="rounded-2xl bg-slate-50 px-5 py-6">
                        <div class="flex items-baseline gap-2.5">
                            <span class="flex h-6 w-6 flex-none items-center justify-center rounded-full bg-slate-200 text-xs font-semibold text-slate-500">{{ $p['n'] }}</span>
                            <h3 class="text-sm font-semibold uppercase tracking-[0.12em] text-slate-500">{{ $p['name'] }}</h3>
                        </div>
                        <p class="mt-3 text-sm text-slate-400">{{ $p['q'] }}</p>
                        <p class="mt-4 text-xs font-medium uppercase tracking-wide text-slate-400">Coming soon</p>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ── Doctrine ─────────────────────────────────────────────────── --}}
        <p class="mt-12 text-center text-xs text-slate-400">
            Facts only. TradeGenome informs — you decide. Never a buy or sell call.
        </p>

    </div>
</x-app-layout>
