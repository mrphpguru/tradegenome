{{--
    Trader Operating System — preview (product-experience validation; sample data only).
    Visual spec: docs/trader-os/img/morningbrief.png — reverse-engineered layout
    (visual fidelity sprint, docs/archive/trader-os/task.md). Beats 1 & 2 content frozen
    (docs/TX-1_BEAT_01_DAY.md, docs/TX-2_BEAT_02_FOCUS.md). No engines, no DB.
--}}
@php
    $session = ['date' => 'Mon 6 Jul 2026', 'time' => '09:14 IST', 'countdown' => '00:15:32'];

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

    // ── Top market strip — reference card anatomy (status word + sub + spark).
    // NIFTY / NAT GAS reuse frozen Beat-1 copy; BANKNIFTY / GOLD are strip-only.
    $strip = [
        [
            'symbol' => 'NIFTY 50', 'price' => '24,873.40', 'chg' => '+0.72%', 'up' => true,
            'status' => $day[0]['headline'],
            'sub' => $day[0]['flag'],
            'tone' => 'wait',
            'spark' => '0,24 8,20 16,22 24,16 32,18 40,12 48,15 56,9 64,12 72,6 80,10 88,4 96,7 104,2',
            'sparkColor' => '#fbbf24',
        ],
        [
            'symbol' => 'BANKNIFTY', 'price' => '51,412.35', 'chg' => '+0.48%', 'up' => true,
            'status' => 'Inside day so far · calm',
            'sub' => 'Holding within yesterday’s range.',
            'tone' => 'wait',
            'spark' => '0,22 8,18 16,20 24,14 32,17 40,13 48,16 56,11 64,14 72,9 80,12 88,8 96,10 104,6',
            'sparkColor' => '#fbbf24',
        ],
        [
            'symbol' => 'NAT GAS (MCX)', 'price' => '186.5', 'chg' => '+1.25%', 'up' => true,
            'status' => $day[1]['headline'],
            'sub' => 'Provisional — the evening US session decides.',
            'tone' => 'stand',
            'spark' => '0,18 8,20 16,16 24,19 32,15 40,18 48,14 56,17 64,13 72,16 80,12 88,14 96,10 104,12',
            'sparkColor' => '#94a3b8',
        ],
        [
            'symbol' => 'GOLD (MCX)', 'price' => '72,118', 'chg' => '-0.12%', 'up' => false,
            'status' => 'Choppy · no range formed yet',
            'sub' => 'Overlapping bars overnight.',
            'tone' => 'stand',
            'spark' => '0,12 8,16 16,10 24,15 32,9 40,14 48,11 56,16 64,10 72,15 80,12 88,17 96,13 104,16',
            'sparkColor' => '#64748b',
        ],
    ];

    // ── Context strip (reference row under market cards) ───────────────────
    $context = [
        ['tone' => 'up',   'lines' => [$day[0]['facts'][0], $day[0]['facts'][1]]],
        ['tone' => 'flat', 'lines' => [$day[0]['facts'][2], $day[0]['facts'][3]]],
        ['tone' => 'flat', 'lines' => [$day[1]['facts'][0]], 'warn' => 'EIA Thursday evening'],
        ['tone' => 'warn', 'flag'  => $day[0]['flag']],
    ];

    // ── Frozen Beat-2 content (do not touch) ────────────────────────────────
    $opportunities = [
        ['name' => 'NIFTY Swing', 'state' => 'READY',    'desc' => 'complete', 'badge' => 'NEW',     'age' => '12m'],
        ['name' => 'Nat Gas',     'state' => 'BUILDING', 'desc' => 'forming',  'badge' => 'UPDATED', 'age' => 'm5'],
        ['name' => 'NIFTY Scalp', 'state' => 'QUIET',    'desc' => 'absent',   'badge' => null,      'age' => null],
    ];

    $oppExplain = [
        ['NIFTY Swing — READY, NEW (12m)', 'all conditions in place 12 min ago.'],
        ['Nat Gas — BUILDING, UPDATED (5m)', 'progressed 5 min ago; not yet complete.'],
        ['NIFTY Scalp — QUIET', 'absent this session — no change, no badge.'],
    ];

    $stateStyles = [
        'READY'    => 'bg-emerald-500/15 text-emerald-300 ring-emerald-400/35',
        'BUILDING' => 'bg-amber-500/15 text-amber-300 ring-amber-400/35',
        'QUIET'    => 'bg-white/[0.04] text-slate-500 ring-white/10',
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

    // ── Left rail — Decision Spine, colored like the reference badges ──────
    $rail = [
        ['n' => 1, 'name' => 'Day',     'q' => 'What kind of day?',        'meta' => 'Glance',      'live' => true,  'badge' => 'bg-sky-500 text-white'],
        ['n' => 2, 'name' => 'Focus',   'q' => 'What deserves attention?', 'meta' => 'Glance',      'live' => true,  'badge' => 'bg-amber-400 text-slate-900'],
        ['n' => 3, 'name' => 'Trust',   'q' => 'Why should I believe it?', 'meta' => 'Coming soon', 'live' => false, 'badge' => 'bg-emerald-600/40 text-emerald-200/50'],
        ['n' => 4, 'name' => 'Trigger', 'q' => 'What am I waiting for?',    'meta' => 'Coming soon', 'live' => false, 'badge' => 'bg-orange-500/40 text-orange-200/50'],
        ['n' => 5, 'name' => 'Self',    'q' => 'Am I ready to execute?',    'meta' => 'Coming soon', 'live' => false, 'badge' => 'bg-violet-500/40 text-violet-200/50'],
    ];

    $placeholders = [
        ['n' => 3, 'name' => 'Trust',   'q' => 'Why should I believe it?'],
        ['n' => 4, 'name' => 'Trigger', 'q' => 'What am I waiting for?'],
        ['n' => 5, 'name' => 'Self',    'q' => 'Am I ready to execute?'],
    ];

    $card = 'rounded border border-white/[0.06] bg-[#0b101c]';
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
<body class="flex h-full min-h-screen flex-col overflow-hidden bg-[#060910] font-sans text-[11px] leading-snug text-slate-300 antialiased">

    {{-- ═══ Header — match morningbrief.png proportions ══════════════════ --}}
    <header class="flex h-11 flex-none items-center gap-3 border-b border-white/[0.06] bg-[#080c16] px-3">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-2" title="Back to TradeGenome">
            <span class="flex h-6 w-6 items-center justify-center rounded bg-gradient-to-br from-primary-500 to-primary-700 text-white">
                <svg viewBox="0 0 24 24" fill="none" class="h-3 w-3" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 17l5-5 4 4 8-9" /><path d="M14 7h6v6" />
                </svg>
            </span>
            <span class="leading-none">
                <span class="block text-[11px] font-bold tracking-[0.06em] text-white">TRADEGENOME</span>
                <span class="mt-0.5 block text-[7px] text-slate-500">Plan with Evidence. Trade with Discipline.</span>
            </span>
        </a>

        <div class="h-5 w-px bg-white/[0.08]"></div>

        <div class="leading-none">
            <span class="block text-[12px] font-bold tracking-[0.08em] text-white">MORNING BRIEF</span>
            <span class="mt-0.5 block text-[10px] font-medium text-sky-400">{{ $session['date'] }} · {{ $session['time'] }}</span>
        </div>

        <div class="ml-auto flex items-center gap-3">
            <div class="hidden items-center gap-2 sm:flex">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-amber-300"><path d="M10 2a.75.75 0 0 1 .75.75v1.5a.75.75 0 0 1-1.5 0v-1.5A.75.75 0 0 1 10 2ZM10 15a.75.75 0 0 1 .75.75v1.5a.75.75 0 0 1-1.5 0v-1.5A.75.75 0 0 1 10 15ZM2 10a.75.75 0 0 1 .75-.75h1.5a.75.75 0 0 1 0 1.5h-1.5A.75.75 0 0 1 2 10ZM15 10a.75.75 0 0 1 .75-.75h1.5a.75.75 0 0 1 0 1.5h-1.5A.75.75 0 0 1 15 10ZM4.22 4.22a.75.75 0 0 1 1.06 0l1.06 1.06a.75.75 0 0 1-1.06 1.06L4.22 5.28a.75.75 0 0 1 0-1.06ZM13.66 13.66a.75.75 0 0 1 1.06 0l1.06 1.06a.75.75 0 1 1-1.06 1.06l-1.06-1.06a.75.75 0 0 1 0-1.06ZM4.22 15.78a.75.75 0 0 1 0-1.06l1.06-1.06a.75.75 0 1 1 1.06 1.06l-1.06 1.06a.75.75 0 0 1-1.06 0ZM13.66 6.34a.75.75 0 0 1 0-1.06l1.06-1.06a.75.75 0 1 1 1.06 1.06l-1.06 1.06a.75.75 0 0 1-1.06 0Z"/><path d="M10 6a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z"/></svg>
                <div class="leading-none">
                    <span class="block text-[8px] text-slate-400">Market opens in</span>
                    <span class="font-mono text-[15px] font-bold tabular-nums tracking-wide text-emerald-400">{{ $session['countdown'] }}</span>
                </div>
            </div>

            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/15 px-2.5 py-1 text-[9px] font-bold uppercase tracking-wider text-emerald-300 ring-1 ring-inset ring-emerald-400/30">
                <span class="relative flex h-1.5 w-1.5">
                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-60"></span>
                    <span class="relative inline-flex h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                </span>
                Live data
            </span>

            <span class="hidden rounded-full bg-amber-400/10 px-2 py-1 text-[9px] font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/25 md:inline">Preview</span>

            <div class="flex items-center gap-2 pl-1">
                <span class="flex h-7 w-7 items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-700 text-[10px] font-semibold text-white ring-2 ring-white/10">R</span>
                <span class="hidden leading-none sm:block">
                    <span class="block text-[11px] font-semibold text-white">Ranjeet</span>
                    <span class="mt-0.5 block text-[8px] text-slate-500">Discretionary Trader</span>
                </span>
            </div>
        </div>
    </header>

    <div class="flex min-h-0 flex-1">

        {{-- Left rail — equal-height numbered beats ──────────────────────── --}}
        <aside class="hidden w-[156px] flex-none flex-col border-r border-white/[0.06] bg-[#080c16] lg:flex">
            <ul class="flex min-h-0 flex-1 flex-col">
                @foreach ($rail as $beat)
                    <li @class([
                        'flex min-h-0 flex-1 items-start gap-2 border-b border-white/[0.05] px-2.5 py-2',
                        'bg-sky-500/[0.06]' => $beat['n'] === 1,
                    ])>
                        <span class="mt-0.5 flex h-[18px] w-[18px] flex-none items-center justify-center rounded-full text-[9px] font-bold {{ $beat['badge'] }}">{{ $beat['n'] }}</span>
                        <div class="min-w-0 leading-tight">
                            <p @class([
                                'text-[10px] font-bold uppercase tracking-[0.1em]',
                                'text-white' => $beat['live'],
                                'text-slate-600' => ! $beat['live'],
                            ])>{{ $beat['name'] }}</p>
                            <p @class([
                                'mt-0.5 text-[8px]',
                                'text-slate-500' => $beat['live'],
                                'text-slate-700' => ! $beat['live'],
                            ])>{{ $beat['meta'] }}</p>
                            <p @class([
                                'mt-1 text-[9px] leading-snug',
                                'text-slate-400' => $beat['live'],
                                'text-slate-700' => ! $beat['live'],
                            ])>{{ $beat['q'] }}</p>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="flex-none border-t border-white/[0.06] p-2">
                <button type="button" class="flex w-full items-center justify-center gap-1.5 rounded border border-white/[0.08] bg-white/[0.02] px-2 py-1.5 text-[9px] font-bold uppercase tracking-wider text-slate-400 hover:bg-white/[0.05] hover:text-slate-200">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path d="M3.5 2A1.5 1.5 0 0 0 2 3.5v13A1.5 1.5 0 0 0 3.5 18h9.75a.75.75 0 0 0 0-1.5H3.5a.25.25 0 0 1-.25-.25V3.5a.25.25 0 0 1 .25-.25h9.75a.75.75 0 0 0 0-1.5H3.5ZM15.28 6.22a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0l-1.75-1.75a.75.75 0 1 1 1.06-1.06l1.22 1.22 3.72-3.72a.75.75 0 0 1 1.06 0Z"/></svg>
                    Quick notes
                </button>
            </div>
        </aside>

        {{-- Main board — 4-row dashboard grid filling the viewport ──────── --}}
        <main class="grid min-w-0 flex-1 grid-cols-12 grid-rows-[minmax(108px,auto)_minmax(52px,auto)_minmax(0,1.2fr)_minmax(0,0.9fr)] gap-1.5 overflow-hidden p-1.5">

            {{-- Row 1 · Market strip — WAIT / STAND DOWN card anatomy ───── --}}
            @foreach ($strip as $m)
                <div @class([
                    'col-span-6 relative flex min-h-0 flex-col overflow-hidden rounded border p-2 xl:col-span-3',
                    'border-amber-400/25 bg-gradient-to-br from-amber-500/[0.09] via-[#0b101c] to-[#0b101c]' => $m['tone'] === 'wait',
                    'border-white/[0.06] bg-[#0b101c]' => $m['tone'] === 'stand',
                ])>
                    <div class="flex items-center gap-1.5">
                        <p class="text-[10px] font-bold tracking-wide text-white">{{ $m['symbol'] }}</p>
                        <p class="ml-auto font-mono text-[10px] font-semibold tabular-nums text-slate-200">{{ $m['price'] }}</p>
                        <p class="font-mono text-[10px] font-bold tabular-nums {{ $m['up'] ? 'text-emerald-400' : 'text-rose-400' }}">{{ $m['chg'] }}</p>
                        <span @class([
                            'h-2 w-2 flex-none rounded-full',
                            'bg-amber-400' => $m['tone'] === 'wait',
                            'bg-slate-500' => $m['tone'] === 'stand',
                        ])></span>
                    </div>

                    <h3 @class([
                        'mt-1.5 text-[16px] font-bold leading-[1.15] tracking-tight',
                        'text-amber-300' => $m['tone'] === 'wait',
                        'text-slate-400' => $m['tone'] === 'stand',
                    ])>{{ $m['status'] }}</h3>

                    <div class="mt-auto flex items-end gap-2 pt-2">
                        <p @class([
                            'min-w-0 flex-1 text-[9px] leading-snug',
                            'text-amber-200/80' => $m['tone'] === 'wait',
                            'text-slate-500' => $m['tone'] === 'stand',
                        ])>{{ $m['sub'] }}</p>
                        <svg viewBox="0 0 104 26" class="h-6 w-[88px] flex-none" fill="none">
                            <polyline points="{{ $m['spark'] }}" stroke="{{ $m['sparkColor'] }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" opacity="0.9"/>
                        </svg>
                    </div>
                </div>
            @endforeach

            {{-- Row 2 · Context strip under the four cards ──────────────── --}}
            <div class="col-span-12 grid grid-cols-2 divide-white/[0.05] {{ $card }} lg:grid-cols-4 lg:divide-x">
                @foreach ($context as $cell)
                    <div class="space-y-1 px-2.5 py-1.5">
                        @foreach ($cell['lines'] ?? [] as $line)
                            <p class="flex items-start gap-1.5 text-[10px] text-slate-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3 w-3 flex-none {{ $cell['tone'] === 'up' ? 'text-emerald-400' : 'text-slate-500' }}">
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
                            <p class="flex items-start gap-1.5 text-[10px] font-semibold text-amber-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3 w-3 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                                {{ $cell['warn'] }}
                            </p>
                        @endisset
                        @isset ($cell['flag'])
                            <p class="flex items-start gap-1.5 text-[10px] font-semibold text-amber-300">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3 w-3 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                                {{ $cell['flag'] }}
                            </p>
                        @endisset
                    </div>
                @endforeach
            </div>

            {{-- Row 3 · Beat 1 instrument panels — setup-panel density ──── --}}
            @foreach ($day as $inst)
                <section x-data="{ open: false }" class="col-span-12 flex min-h-0 flex-col overflow-hidden xl:col-span-6 {{ $card }}">
                    <div class="flex flex-none items-center gap-2 border-b border-white/[0.05] px-2.5 py-1.5">
                        <p class="text-[11px] font-bold tracking-wide text-white">{{ $inst['symbol'] }}</p>
                        <span class="text-slate-700">·</span>
                        <p @class([
                            'min-w-0 flex-1 truncate text-[10px] font-semibold',
                            'text-slate-300' => ! $inst['provisional'],
                            'text-slate-500' => $inst['provisional'],
                        ])>{{ $inst['headline'] }}</p>
                        @if ($inst['provisional'])
                            <span class="flex-none rounded bg-white/5 px-1.5 py-0.5 text-[8px] font-bold uppercase tracking-wide text-slate-500 ring-1 ring-inset ring-white/10">Provisional</span>
                        @endif
                    </div>

                    <div class="grid min-h-0 flex-1 grid-cols-[1fr_minmax(120px,0.85fr)] gap-2 overflow-hidden p-2">
                        <div class="grid grid-cols-2 content-start gap-x-3 gap-y-2.5">
                            @foreach ($inst['facts'] as $fact)
                                <div class="min-w-0">
                                    @if ($fact[1])
                                        <p class="text-[8px] font-bold uppercase tracking-[0.1em] text-slate-500">{{ $fact[0] }}</p>
                                        <p class="mt-0.5 text-[13px] font-bold leading-tight text-white">{{ $fact[1] }}</p>
                                    @else
                                        <p class="text-[13px] font-bold leading-tight text-amber-300">{{ $fact[0] }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        {{-- Decorative density panel (presentation only) --}}
                        <div class="flex min-h-0 flex-col rounded border border-white/[0.05] bg-black/20 p-1.5">
                            <p class="text-[7px] font-bold uppercase tracking-wider text-slate-600">Session shape</p>
                            <svg viewBox="0 0 120 64" class="mt-1 min-h-0 w-full flex-1" preserveAspectRatio="none">
                                <line x1="0" y1="48" x2="120" y2="48" stroke="#1e293b" stroke-width="1"/>
                                <line x1="0" y1="32" x2="120" y2="32" stroke="#1e293b" stroke-width="1" stroke-dasharray="2 2"/>
                                <line x1="0" y1="16" x2="120" y2="16" stroke="#1e293b" stroke-width="1"/>
                                @if ($inst['provisional'])
                                    <polyline points="0,40 20,38 40,42 60,36 80,39 100,34 120,37" fill="none" stroke="#64748b" stroke-width="1.5"/>
                                @else
                                    <polyline points="0,44 15,40 30,42 45,28 60,30 75,18 90,20 105,10 120,12" fill="none" stroke="#34d399" stroke-width="1.5"/>
                                    <line x1="0" y1="22" x2="120" y2="22" stroke="#fbbf24" stroke-width="1" stroke-dasharray="3 2" opacity="0.5"/>
                                @endif
                            </svg>
                            <div class="mt-1 flex gap-1">
                                @foreach (['m5','m15','1H','4H','1D'] as $tf)
                                    <span @class([
                                        'rounded px-1 py-0.5 text-[7px] font-bold',
                                        'bg-white/10 text-slate-300' => $tf === 'm15',
                                        'text-slate-600' => $tf !== 'm15',
                                    ])>{{ $tf }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    @if ($inst['flag'])
                        <p class="mx-2 mb-1.5 flex flex-none items-start gap-1.5 rounded bg-amber-400/[0.07] px-2 py-1 text-[10px] font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/20">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-3 w-3 flex-none text-amber-400"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.515 2.625H3.72c-1.345 0-2.188-1.458-1.515-2.625L8.485 2.495zM10 6a.75.75 0 0 0-.75.75v3.5a.75.75 0 0 0 1.5 0v-3.5A.75.75 0 0 0 10 6zm0 8a1 1 0 1 0 0-2 1 1 0 0 0 0 2z" clip-rule="evenodd"/></svg>
                            {{ $inst['flag'] }}
                        </p>
                    @endif

                    <div class="mt-auto flex-none border-t border-white/[0.05] px-2.5 py-1">
                        <button type="button" x-on:click="open = !open"
                                class="inline-flex items-center gap-1 text-[9px] font-bold uppercase tracking-wide text-primary-300 hover:text-primary-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-2.5 w-2.5 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                            <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
                        </button>
                        <div x-show="open" x-collapse x-cloak class="mt-1 max-h-20 overflow-y-auto rounded bg-black/30 p-2">
                            <dl class="space-y-1 text-[10px] leading-relaxed text-slate-400">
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

            {{-- Row 4 · Opportunity Board (widget) + Beat 3–5 placeholders ─ --}}
            <section x-data="{ open: false }" class="col-span-12 flex min-h-0 flex-col overflow-hidden xl:col-span-6 {{ $card }}">
                <div class="flex flex-none items-center justify-between border-b border-white/[0.05] px-2.5 py-1.5">
                    <h2 class="text-[10px] font-bold uppercase tracking-[0.14em] text-white">Opportunity Board</h2>
                    <p class="text-[8px] text-slate-600">No badge = unchanged</p>
                </div>

                <ul class="flex min-h-0 flex-1 flex-col gap-1 overflow-hidden p-1.5">
                    @foreach ($opportunities as $opp)
                        <li @class([
                            'flex min-h-0 flex-1 items-center gap-2 rounded border px-2',
                            'border-emerald-400/25 bg-emerald-500/[0.07]' => $opp['state'] === 'READY',
                            'border-amber-400/25 bg-amber-500/[0.06]' => $opp['state'] === 'BUILDING',
                            'border-white/[0.05] bg-white/[0.015] opacity-50' => $opp['state'] === 'QUIET',
                        ])>
                            <span class="h-2 w-2 flex-none rounded-full {{ $stateDots[$opp['state']] }}"></span>
                            <span class="inline-flex w-[62px] flex-none justify-center rounded px-1 py-0.5 text-[8px] font-bold uppercase tracking-wide ring-1 ring-inset {{ $stateStyles[$opp['state']] }}">
                                {{ $opp['state'] }}
                            </span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[11px] font-bold text-white">{{ $opp['name'] }}</p>
                                <p class="text-[9px] text-slate-500">{{ $opp['desc'] }}</p>
                            </div>
                            @if ($opp['badge'])
                                <span class="inline-flex flex-none items-center rounded px-1.5 py-0.5 font-mono text-[8px] font-bold ring-1 ring-inset {{ $badgeStyles[$opp['badge']] }}">
                                    {{ $opp['badge'] }} · {{ $opp['age'] }}
                                </span>
                            @endif
                        </li>
                    @endforeach
                </ul>

                <div class="mt-auto flex-none border-t border-white/[0.05] px-2.5 py-1">
                    <button type="button" x-on:click="open = !open"
                            class="inline-flex items-center gap-1 text-[9px] font-bold uppercase tracking-wide text-primary-300 hover:text-primary-200">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-2.5 w-2.5 transition-transform duration-200" :class="open && 'rotate-90'"><path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 0 1 1.06-.02l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 1 1-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 0 1-.02-1.06z" clip-rule="evenodd"/></svg>
                        <span x-text="open ? 'Hide' : 'Explain'">Explain</span>
                    </button>
                    <div x-show="open" x-collapse x-cloak class="mt-1 max-h-16 overflow-y-auto rounded bg-black/30 p-2">
                        <dl class="space-y-1 text-[10px] leading-relaxed text-slate-400">
                            @foreach ($oppExplain as $row)
                                <div>
                                    <dt class="inline font-bold text-slate-200">{{ $row[0] }}:</dt>
                                    <dd class="inline"> {{ $row[1] }}</dd>
                                </div>
                            @endforeach
                            <p class="pt-0.5 italic text-slate-500">Ranked Ready → Building → Quiet. Recency scaled to each strategy’s timeframe, not your last visit. Mechanical, not an opinion.</p>
                        </dl>
                    </div>
                </div>
            </section>

            @foreach ($placeholders as $p)
                <div class="col-span-4 flex min-h-0 flex-col overflow-hidden xl:col-span-2 {{ $card }}">
                    <div class="flex flex-none items-center gap-1.5 border-b border-white/[0.05] px-2 py-1.5">
                        <span class="flex h-3.5 w-3.5 flex-none items-center justify-center rounded-full bg-white/[0.04] text-[8px] font-bold text-slate-600 ring-1 ring-inset ring-white/[0.08]">{{ $p['n'] }}</span>
                        <h3 class="truncate text-[9px] font-bold uppercase tracking-[0.12em] text-slate-500">{{ $p['name'] }}</h3>
                    </div>
                    <div class="flex min-h-0 flex-1 flex-col px-2.5 py-2">
                        <p class="text-[10px] leading-snug text-slate-600">{{ $p['q'] }}</p>
                        <p class="mt-1.5 text-[8px] font-bold uppercase tracking-[0.12em] text-slate-700">Coming soon</p>
                        <div class="mt-auto space-y-1.5 pt-3 opacity-25">
                            <div class="flex items-end gap-0.5">
                                @foreach ([40,55,35,70,45,60,30,50] as $h)
                                    <div class="flex-1 rounded-sm bg-slate-500" style="height: {{ $h / 4 }}px"></div>
                                @endforeach
                            </div>
                            <div class="h-1 w-full rounded-sm bg-white/[0.06]"></div>
                            <div class="h-1 w-3/4 rounded-sm bg-white/[0.06]"></div>
                        </div>
                    </div>
                </div>
            @endforeach
        </main>
    </div>

    <footer class="flex h-7 flex-none items-center justify-between gap-3 border-t border-white/[0.06] bg-[#080c16] px-3">
        <p class="truncate text-[10px] font-medium text-sky-300/70">
            <span class="mr-1 font-serif text-slate-600">“</span>Facts only. TradeGenome informs — you decide.<span class="ml-1 font-serif text-slate-600">”</span>
        </p>
        <div class="flex flex-none items-center gap-3">
            <p class="hidden text-[9px] font-medium text-amber-300/70 sm:block">Expiry week · 2 days</p>
            <span class="hidden h-1 w-1 rounded-full bg-slate-700 sm:block"></span>
            <p class="text-[9px] text-slate-500">Never a buy or sell call.</p>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
