{{--
    Trader Operating System — preview (product-experience validation; sample data only).
    Visual spec: docs/trader-os/img/morningbrief.png — reverse-engineered layout
    (visual fidelity sprint, docs/trader-os/task.md). Beats 1 & 2 content frozen
    (docs/TX-1_BEAT_01_DAY.md, docs/TX-2_BEAT_02_FOCUS.md). No engines, no DB.
--}}
@php
    $session = ['date' => 'Mon 6 Jul 2026', 'time' => '09:14 IST'];

    // ── Frozen Beat-1 content (do not touch) ────────────────────────────────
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

    // ── Top market strip (visual-density row per the reference — 4 cards). ──
    // NIFTY / NAT GAS reuse the frozen Beat-1 copy; BANKNIFTY / GOLD are
    // strip-only sample instruments (no Beat-1 read yet). Prices sampled from
    // the reference image. Sparklines are decorative sample shapes.
    $strip = [
        [
            'symbol' => 'NIFTY 50', 'price' => '24,873.40', 'chg' => '+0.72%', 'up' => true,
            'headline' => $day[0]['headline'],
            'sub' => $day[0]['flag'], 'subWarn' => true,
            'tone' => 'active', 'dot' => 'bg-amber-400',
            'spark' => '0,24 8,20 16,22 24,16 32,18 40,12 48,15 56,9 64,12 72,6 80,10 88,4 96,7 104,2',
        ],
        [
            'symbol' => 'BANKNIFTY', 'price' => '51,412.35', 'chg' => '+0.48%', 'up' => true,
            'headline' => 'Inside day so far · calm',
            'sub' => 'Holding within yesterday’s range.',
            'tone' => 'active', 'dot' => 'bg-emerald-400',
            'spark' => '0,22 8,18 16,20 24,14 32,17 40,13 48,16 56,11 64,14 72,9 80,12 88,8 96,10 104,6',
        ],
        [
            'symbol' => 'NAT GAS (MCX)', 'price' => '186.5', 'chg' => '+1.25%', 'up' => true,
            'headline' => $day[1]['headline'],
            'sub' => 'Provisional — the evening US session decides.',
            'tone' => 'muted', 'dot' => 'bg-slate-500',
            'spark' => '0,18 8,20 16,16 24,19 32,15 40,18 48,14 56,17 64,13 72,16 80,12 88,14 96,10 104,12',
        ],
        [
            'symbol' => 'GOLD (MCX)', 'price' => '72,118', 'chg' => '-0.12%', 'up' => false,
            'headline' => 'Choppy · no range formed yet',
            'sub' => 'Overlapping bars overnight.',
            'tone' => 'muted', 'dot' => 'bg-slate-500',
            'spark' => '0,12 8,16 16,10 24,15 32,9 40,14 48,11 56,16 64,10 72,15 80,12 88,17 96,13 104,16',
        ],
    ];

    // ── Context strip cells (reference row 2) — existing facts, re-laid-out. ─
    $context = [
        ['tone' => 'up',    'lines' => [$day[0]['facts'][0], $day[0]['facts'][1]]],
        ['tone' => 'flat',  'lines' => [$day[0]['facts'][2], $day[0]['facts'][3]]],
        ['tone' => 'flat',  'lines' => [$day[1]['facts'][0]], 'warn' => 'EIA Thursday evening'],
        ['tone' => 'warn',  'flag'  => $day[0]['flag']],
    ];

    // ── Frozen Beat-2 content (do not touch) ────────────────────────────────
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
        'READY'    => 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/30',
        'BUILDING' => 'bg-amber-500/10 text-amber-300 ring-amber-400/30',
        'QUIET'    => 'bg-white/5 text-slate-400 ring-white/10',
    ];
    $badgeStyles = [
        'NEW'     => 'text-emerald-300 bg-emerald-500/10 ring-emerald-400/30',
        'UPDATED' => 'text-sky-300 bg-sky-500/10 ring-sky-400/30',
    ];
    $stateDots = [
        'READY'    => 'bg-emerald-400',
        'BUILDING' => 'bg-amber-400',
        'QUIET'    => 'bg-slate-600',
    ];

    // ── Left rail — the five beats of the Decision Spine. ───────────────────
    $rail = [
        ['n' => 1, 'name' => 'Day',     'q' => 'What kind of day?',        'live' => true],
        ['n' => 2, 'name' => 'Focus',   'q' => 'What deserves attention?', 'live' => true],
        ['n' => 3, 'name' => 'Trust',   'q' => 'Why should I believe it?', 'live' => false],
        ['n' => 4, 'name' => 'Trigger', 'q' => 'What am I waiting for?',    'live' => false],
        ['n' => 5, 'name' => 'Self',    'q' => 'Am I ready to execute?',    'live' => false],
    ];

    $placeholders = [
        ['n' => 3, 'name' => 'Trust',   'q' => 'Why should I believe it?'],
        ['n' => 4, 'name' => 'Trigger', 'q' => 'What am I waiting for?'],
        ['n' => 5, 'name' => 'Self',    'q' => 'Am I ready to execute?'],
    ];

    $card = 'rounded-lg border border-white/[0.08] bg-[#0e1424]';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Morning Brief — TradeGenome</title>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    <style>[x-cloak]{display:none!important}</style>
</head>
<body class="flex h-full min-h-screen flex-col overflow-hidden bg-[#080b14] font-sans text-[12px] leading-snug text-slate-300 antialiased">

    {{-- ═══ Header bar ═══════════════════════════════════════════════════ --}}
    <header class="flex h-14 flex-none items-center gap-4 border-b border-white/[0.07] px-4">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-2.5" title="Back to TradeGenome">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br from-primary-500 to-primary-700 text-white">
                <svg viewBox="0 0 24 24" fill="none" class="h-4 w-4" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 17l5-5 4 4 8-9" /><path d="M14 7h6v6" />
                </svg>
            </span>
            <span class="leading-tight">
                <span class="block text-[13px] font-bold tracking-wide text-white">TRADEGENOME</span>
                <span class="block text-[9px] text-slate-500">Plan with Evidence. Trade with Discipline.</span>
            </span>
        </a>

        <div class="h-8 w-px bg-white/[0.07]"></div>

        <div class="leading-tight">
            <span class="block text-[15px] font-bold tracking-wide text-white">MORNING BRIEF</span>
            <span class="block text-[11px] font-medium text-sky-300/90">{{ $session['date'] }} · {{ $session['time'] }}</span>
        </div>

        <div class="ml-auto flex items-center gap-3">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-400/10 px-2.5 py-1 text-[11px] font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/25">
                <span class="h-1.5 w-1.5 rounded-full bg-amber-400"></span>
                Preview · sample data
            </span>
            <span class="flex items-center gap-2">
                <span class="flex h-8 w-8 items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-700 text-xs font-semibold text-white">R</span>
                <span class="hidden text-xs font-medium text-slate-300 sm:block">Ranjeet</span>
            </span>
        </div>
    </header>

    {{-- ═══ Rail + board ═════════════════════════════════════════════════ --}}
    <div class="flex min-h-0 flex-1">

        {{-- Left rail · Decision Spine --}}
        <aside class="hidden w-44 flex-none flex-col border-r border-white/[0.07] lg:flex">
            <ul class="flex flex-1 flex-col">
                @foreach ($rail as $beat)
                    <li @class([
                        'flex flex-1 items-start gap-2.5 border-b border-white/[0.05] px-3 py-3',
                        'bg-white/[0.03]' => $beat['live'],
                    ])>
                        <span @class([
                            'mt-px flex h-5 w-5 flex-none items-center justify-center rounded-full text-[10px] font-bold ring-1 ring-inset',
                            'bg-primary-500/25 text-primary-200 ring-primary-400/40' => $beat['live'],
                            'text-slate-600 ring-white/10' => ! $beat['live'],
                        ])>{{ $beat['n'] }}</span>
                        <div class="min-w-0 leading-tight">
                            <p @class([
                                'text-[11px] font-bold uppercase tracking-[0.1em]',
                                'text-white' => $beat['live'],
                                'text-slate-600' => ! $beat['live'],
                            ])>{{ $beat['name'] }}</p>
                            <p @class([
                                'mt-1 text-[10px] leading-snug',
                                'text-slate-500' => $beat['live'],
                                'text-slate-700' => ! $beat['live'],
                            ])>{{ $beat['q'] }}</p>
                            @unless ($beat['live'])
                                <p class="mt-1 text-[9px] font-semibold uppercase tracking-wide text-slate-700">Coming soon</p>
                            @endunless
                        </div>
                    </li>
                @endforeach
            </ul>
        </aside>

        {{-- Main board — strict 12-col dashboard grid --}}
        <main class="grid min-w-0 flex-1 auto-rows-min grid-cols-12 gap-2.5 overflow-y-auto p-2.5 xl:[grid-template-rows:min-content_min-content_1fr_1fr]">

            {{-- ── Row 1 · Market strip (4 cards) ────────────────────────── --}}
            @foreach ($strip as $m)
                <div @class([
                    'col-span-6 rounded-lg border p-3 xl:col-span-3',
                    'border-emerald-400/25 bg-gradient-to-br from-emerald-500/[0.10] via-[#0e1424] to-[#0e1424]' => $m['tone'] === 'active',
                    'border-white/[0.08] bg-[#0e1424]' => $m['tone'] === 'muted',
                ])>
                    <div class="flex items-center gap-2">
                        <p class="text-[12px] font-bold tracking-wide text-white">{{ $m['symbol'] }}</p>
                        <p class="ml-auto text-[12px] font-semibold text-slate-200">{{ $m['price'] }}</p>
                        <p class="text-[11px] font-bold {{ $m['up'] ? 'text-emerald-400' : 'text-rose-400' }}">{{ $m['chg'] }}</p>
                        <span class="h-2 w-2 flex-none rounded-full {{ $m['dot'] }}"></span>
                    </div>
                    <h3 @class([
                        'mt-1.5 text-[17px] font-bold leading-tight tracking-tight',
                        'text-white' => $m['tone'] === 'active',
                        'text-slate-400' => $m['tone'] === 'muted',
                    ])>{{ $m['headline'] }}</h3>
                    <div class="mt-1.5 flex items-end gap-3">
                        <p class="min-w-0 flex-1 text-[11px] leading-snug {{ ($m['subWarn'] ?? false) ? 'text-amber-300' : 'text-slate-500' }}">{{ $m['sub'] }}</p>
                        <svg viewBox="0 0 104 26" class="h-7 w-28 flex-none" fill="none">
                            <polyline points="{{ $m['spark'] }}" stroke="{{ $m['up'] ? '#34d399' : '#64748b' }}" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" opacity="0.85"/>
                        </svg>
                    </div>
                </div>
            @endforeach

            {{-- ── Row 2 · Context strip ─────────────────────────────────── --}}
            <div class="col-span-12 grid grid-cols-2 divide-white/[0.06] {{ $card }} lg:grid-cols-4 lg:divide-x">
                @foreach ($context as $cell)
                    <div class="space-y-1.5 p-3">
                        @foreach ($cell['lines'] ?? [] as $line)
                            <p class="flex items-start gap-2 text-[12px] text-slate-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3.5 w-3.5 flex-none {{ $cell['tone'] === 'up' ? 'text-emerald-400' : 'text-slate-500' }}">
                                    @if ($cell['tone'] === 'up')
                                        <path fill-rule="evenodd" d="M10 17a.75.75 0 0 1-.75-.75V5.612L5.29 9.77a.75.75 0 0 1-1.08-1.04l5.25-5.5a.75.75 0 0 1 1.08 0l5.25 5.5a.75.75 0 1 1-1.08 1.04l-3.96-4.158V16.25A.75.75 0 0 1 10 17Z" clip-rule="evenodd"/>
                                    @else
                                        <path fill-rule="evenodd" d="M2 10a.75.75 0 0 1 .75-.75h12.59l-2.1-1.95a.75.75 0 1 1 1.02-1.1l3.5 3.25a.75.75 0 0 1 0 1.1l-3.5 3.25a.75.75 0 1 1-1.02-1.1l2.1-1.95H2.75A.75.75 0 0 1 2 10Z" clip-rule="evenodd"/>
                                    @endif
                                </svg>
                                <span>{{ $line[0] }}@if ($line[1]) — <span class="font-semibold text-white">{{ $line[1] }}</span>@endif</span>
                            </p>
                        @endforeach
                        @isset ($cell['warn'])
                            <p class="flex items-start gap-2 text-[12px] font-semibold text-amber-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3.5 w-3.5 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                                {{ $cell['warn'] }}
                            </p>
                        @endisset
                        @isset ($cell['flag'])
                            <p class="flex items-start gap-2 text-[12px] font-semibold text-amber-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3.5 w-3.5 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                                {{ $cell['flag'] }}
                            </p>
                        @endisset
                    </div>
                @endforeach
            </div>

            {{-- ── Row 3 · Instrument panels (Beat 1 detail) ─────────────── --}}
            @foreach ($day as $inst)
                <section x-data="{ open: false }" class="col-span-12 flex flex-col xl:col-span-6 {{ $card }}">
                    <div class="flex items-center gap-2.5 border-b border-white/[0.06] px-4 py-2.5">
                        <p class="text-[13px] font-bold tracking-wide text-white">{{ $inst['symbol'] }}</p>
                        <span class="text-slate-600">·</span>
                        <p @class([
                            'truncate text-[12px] font-semibold',
                            'text-slate-300' => ! $inst['provisional'],
                            'text-slate-500' => $inst['provisional'],
                        ])>{{ $inst['headline'] }}</p>
                        @if ($inst['provisional'])
                            <span class="ml-auto flex-none rounded bg-white/5 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-slate-500 ring-1 ring-inset ring-white/10">Provisional</span>
                        @endif
                    </div>

                    <div class="grid flex-1 grid-cols-1 content-around gap-x-4 gap-y-2.5 p-4 sm:grid-cols-2">
                        @foreach ($inst['facts'] as $fact)
                            <div>
                                <p class="text-[10px] font-bold uppercase tracking-[0.08em] text-slate-500">{{ $fact[0] }}</p>
                                @if ($fact[1])
                                    <p class="mt-0.5 text-[13px] font-semibold text-white">{{ $fact[1] }}</p>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    @if ($inst['flag'])
                        <p class="mx-4 mb-3 flex items-start gap-2 rounded-md bg-amber-400/[0.07] px-3 py-2 text-[12px] font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/20">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3.5 w-3.5 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                            {{ $inst['flag'] }}
                        </p>
                    @endif

                    <div class="mt-auto border-t border-white/[0.06] px-4 py-2">
                        <button type="button" x-on:click="open = !open"
                                class="inline-flex items-center gap-1 text-[10px] font-bold uppercase tracking-wide text-primary-300 hover:text-primary-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                            <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
                        </button>
                        <div x-show="open" x-collapse x-cloak class="mt-2 rounded-md bg-black/25 p-3">
                            <dl class="space-y-1.5 text-[12px] leading-relaxed text-slate-400">
                                @foreach ($inst['explain'] as $row)
                                    <div>
                                        <dt class="inline font-bold text-slate-200">{{ $row[0] }}:</dt>
                                        <dd class="inline"> {{ $row[1] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    </div>
                </section>
            @endforeach

            {{-- ── Row 4 · Opportunity Board widget + coming-soon widgets ── --}}
            <section x-data="{ open: false }" class="col-span-12 flex flex-col xl:col-span-6 {{ $card }}">
                <div class="flex items-center justify-between border-b border-white/[0.06] px-4 py-2.5">
                    <h2 class="text-[11px] font-bold uppercase tracking-[0.14em] text-white">Opportunity Board</h2>
                    <p class="text-[10px] text-slate-600">No badge = nothing changed.</p>
                </div>

                <ul class="flex flex-1 flex-col divide-y divide-white/[0.05] px-4">
                    @foreach ($opportunities as $opp)
                        <li @class([
                            'flex flex-1 items-center gap-3 py-2',
                            'opacity-50' => $opp['state'] === 'QUIET',
                        ])>
                            <span class="inline-flex w-[72px] flex-none justify-center rounded px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide ring-1 ring-inset {{ $stateStyles[$opp['state']] }}">
                                {{ $opp['state'] }}
                            </span>
                            <div class="flex min-w-0 items-baseline gap-2">
                                <p class="text-[12px] font-bold text-white">{{ $opp['name'] }}</p>
                                <p class="text-[11px] text-slate-500">{{ $opp['desc'] }}</p>
                            </div>
                            <span class="ml-auto flex items-center gap-2">
                                @if ($opp['badge'])
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 font-mono text-[9px] font-bold ring-1 ring-inset {{ $badgeStyles[$opp['badge']] }}">
                                        {{ $opp['badge'] }} · {{ $opp['age'] }}
                                    </span>
                                @endif
                                <span class="h-2 w-2 flex-none rounded-full {{ $stateDots[$opp['state']] }}"></span>
                            </span>
                        </li>
                    @endforeach
                </ul>

                <div class="mt-auto border-t border-white/[0.06] px-4 py-2">
                    <button type="button" x-on:click="open = !open"
                            class="inline-flex items-center gap-1 text-[10px] font-bold uppercase tracking-wide text-primary-300 hover:text-primary-200">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                        <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
                    </button>
                    <div x-show="open" x-collapse x-cloak class="mt-2 rounded-md bg-black/25 p-3">
                        <dl class="space-y-1.5 text-[12px] leading-relaxed text-slate-400">
                            @foreach ($oppExplain as $row)
                                <div>
                                    <dt class="inline font-bold text-slate-200">{{ $row[0] }}:</dt>
                                    <dd class="inline"> {{ $row[1] }}</dd>
                                </div>
                            @endforeach
                            <p class="pt-1 italic text-slate-500">Ranked Ready → Building → Quiet. Recency scaled to each strategy’s timeframe, not your last visit. Mechanical, not an opinion.</p>
                        </dl>
                    </div>
                </div>
            </section>

            @foreach ($placeholders as $p)
                <div class="col-span-4 flex flex-col xl:col-span-2 {{ $card }}">
                    <div class="flex items-center gap-2 border-b border-white/[0.06] px-3 py-2.5">
                        <span class="flex h-4 w-4 flex-none items-center justify-center rounded-full bg-white/5 text-[9px] font-bold text-slate-500 ring-1 ring-inset ring-white/10">{{ $p['n'] }}</span>
                        <h3 class="truncate text-[10px] font-bold uppercase tracking-[0.12em] text-slate-500">{{ $p['name'] }}</h3>
                    </div>
                    <div class="flex flex-1 flex-col justify-center px-3 py-3">
                        <p class="text-[11px] leading-snug text-slate-600">{{ $p['q'] }}</p>
                        <p class="mt-2.5 text-[9px] font-bold uppercase tracking-[0.1em] text-slate-700">Coming soon</p>
                    </div>
                </div>
            @endforeach
        </main>
    </div>

    {{-- ═══ Footer bar · doctrine ════════════════════════════════════════ --}}
    <footer class="flex h-10 flex-none items-center justify-between gap-4 border-t border-white/[0.07] px-4">
        <p class="truncate text-[12px] font-medium text-sky-300/80">
            <span class="mr-1 font-serif text-slate-500">“</span>Facts only. TradeGenome informs — you decide.<span class="ml-1 font-serif text-slate-500">”</span>
        </p>
        <p class="flex-none text-[11px] text-slate-500">Never a buy or sell call.</p>
    </footer>

    @livewireScripts
</body>
</html>
