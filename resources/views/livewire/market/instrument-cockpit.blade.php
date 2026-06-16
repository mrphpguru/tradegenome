<div wire:poll.30s class="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
    @php
        $m = $c->match;
        $coldStart = $m->isColdStart();
        $score = $m->score;
        $band = $score === null ? 'slate' : ($score >= 60 ? 'emerald' : ($score >= 40 ? 'amber' : 'rose'));
        $arcColor = ['emerald' => 'text-emerald-500', 'amber' => 'text-amber-500', 'rose' => 'text-rose-500', 'slate' => 'text-slate-300'][$band];
        $scoreColor = ['emerald' => 'text-emerald-600', 'amber' => 'text-amber-600', 'rose' => 'text-rose-600', 'slate' => 'text-slate-900'][$band];
        $accentBar = ['emerald' => 'from-emerald-500/0 via-emerald-500/50 to-emerald-500/0', 'amber' => 'from-amber-500/0 via-amber-500/50 to-amber-500/0', 'rose' => 'from-rose-500/0 via-rose-500/50 to-rose-500/0', 'slate' => 'from-slate-300/0 via-slate-300/50 to-slate-300/0'][$band];
        $noTrade = $coldStart || ($score !== null && $score < 40);
        $circ = 263.894; // 2·π·42
        $offset = $score === null ? $circ : $circ * (1 - $score / 100);
        $progress = $m->needed > 0 ? min(100, round($m->sampleSize / $m->needed * 100)) : 0;
        $dirLabel = fn ($d) => ['bull' => 'Bullish', 'bear' => 'Bearish', 'neutral' => 'Neutral'][$d] ?? ucfirst($d);
        $tierClass = [
            'High' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            'Medium' => 'bg-sky-50 text-sky-700 ring-sky-200',
            'Low' => 'bg-slate-50 text-slate-500 ring-slate-200',
            'Validating' => 'bg-amber-50 text-amber-700 ring-amber-200',
        ];
    @endphp

    {{-- Top bar --}}
    <div class="flex items-center justify-between gap-2">
        <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 text-sm font-medium text-slate-400 transition hover:text-slate-700">‹ Markets</a>
        <div class="flex items-center gap-2">
            <span class="text-lg font-bold tracking-tight text-slate-900">{{ $c->symbol }}</span>
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1',
                'bg-emerald-50 text-emerald-700 ring-emerald-200' => $c->marketOpen,
                'bg-slate-50 text-slate-500 ring-slate-200' => ! $c->marketOpen,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'animate-pulse bg-emerald-500' => $c->marketOpen, 'bg-slate-400' => ! $c->marketOpen])></span>
                {{ $c->mode }}
            </span>
        </div>
        <div class="inline-flex rounded-full bg-slate-100 p-0.5 text-xs">
            <button wire:click="setView('simple')" @class(['rounded-full px-3 py-1 font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $this->view === 'simple', 'text-slate-400' => $this->view !== 'simple'])>Simple</button>
            <button wire:click="setView('pro')" @class(['rounded-full px-3 py-1 font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $this->view === 'pro', 'text-slate-400' => $this->view !== 'pro'])>Pro</button>
        </div>
    </div>

    @if ($this->view === 'pro')
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white px-4 py-12 text-center text-sm text-slate-500">
            Pro view is a later phase. Switch back to Simple.
        </div>
    @else
        {{-- Desktop: hero-dominant two-thirds + a market/setups side rail. Mobile: single stack. --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">
            <div class="space-y-6 lg:col-span-2">
                {{-- ① YOUR STATUS TODAY — the dominant hero (User → Market), in the app's light card style --}}
                <div class="relative overflow-hidden rounded-2xl border border-slate-200 bg-white p-5 shadow-sm lg:p-6">
                    <span class="absolute inset-x-0 top-0 h-px bg-gradient-to-r {{ $accentBar }}"></span>

                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Your status today</span>
                        <span class="rounded-full bg-slate-50 px-2.5 py-0.5 text-[11px] font-medium text-slate-600 ring-1 ring-slate-200">{{ $m->regimeLabel ?? 'Environment forming' }}</span>
                    </div>

                    @if ($coldStart)
                        <div class="mt-5">
                            <div class="text-xl font-bold text-slate-900">Building your profile</div>
                            <p class="mt-1.5 text-sm text-slate-500">
                                <span class="font-semibold text-slate-900">{{ $m->sampleSize }}</span> of {{ $m->needed }} trades in this market type before a Market Match appears.
                            </p>
                            <div class="mt-4 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full rounded-full bg-gradient-to-r from-primary-500 to-primary-400 transition-all" style="width: {{ max(4, $progress) }}%"></div>
                            </div>
                        </div>
                    @else
                        <div class="mt-5 flex items-center gap-5 lg:gap-8">
                            <div class="relative h-28 w-28 flex-none lg:h-32 lg:w-32">
                                <svg viewBox="0 0 100 100" class="h-full w-full -rotate-90">
                                    <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" class="text-slate-100" />
                                    <circle cx="50" cy="50" r="42" fill="none" stroke="currentColor" stroke-width="8" stroke-linecap="round"
                                        class="{{ $arcColor }} transition-all duration-700" stroke-dasharray="{{ $circ }}" stroke-dashoffset="{{ $offset }}" />
                                </svg>
                                <div class="absolute inset-0 flex flex-col items-center justify-center">
                                    <span class="text-3xl font-bold leading-none {{ $scoreColor }} lg:text-4xl">{{ $score }}</span>
                                    <span class="mt-0.5 text-[10px] font-medium uppercase tracking-wider text-slate-400">/ 100</span>
                                </div>
                            </div>
                            <div class="min-w-0">
                                <div class="text-[11px] font-semibold uppercase tracking-[0.14em] text-primary-600">Market Match</div>
                                <p class="mt-1 text-sm leading-snug text-slate-600">
                                    Your record across <span class="font-semibold text-slate-900">{{ $m->sampleSize }}</span> trades in this market type.
                                </p>
                                <div class="mt-2.5 flex flex-wrap gap-2 text-xs">
                                    @if ($m->winRate !== null)
                                        <span class="rounded-lg bg-slate-50 px-2 py-1 font-medium text-slate-700 ring-1 ring-slate-200">{{ round($m->winRate * 100) }}% win</span>
                                    @endif
                                    @if ($m->avgR !== null)
                                        <span class="rounded-lg bg-slate-50 px-2 py-1 font-medium text-slate-700 ring-1 ring-slate-200">{{ number_format($m->avgR, 2) }}R avg</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif

                    {{-- sub-cards --}}
                    <div class="mt-5 grid grid-cols-2 gap-3">
                        <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Today's environment</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-900">{{ $m->regimeLabel ?? 'Not classified yet' }}</div>
                        </div>
                        <div class="rounded-xl border border-slate-100 bg-slate-50 px-3 py-2.5">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Your record here</div>
                            <div class="mt-0.5 text-sm font-semibold text-slate-900">
                                <span class="text-emerald-600">{{ $m->byDirection['long']['n'] }}</span> long
                                · <span class="text-rose-600">{{ $m->byDirection['short']['n'] }}</span> short
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ⑦ No-Trade analysis --}}
                @if ($noTrade)
                    <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-gradient-to-br from-amber-50 to-white p-4 shadow-sm">
                        <span class="mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-full bg-amber-100 text-amber-600">⏸</span>
                        <div>
                            <div class="text-sm font-bold text-amber-900">Standing aside is a position</div>
                            <p class="mt-0.5 text-xs leading-relaxed text-amber-700">
                                @if ($coldStart)
                                    Your record in this market type is limited (n={{ $m->sampleSize }}, need {{ $m->needed }}).
                                @else
                                    Your past outcomes in this market type are low ({{ $score }}/100).
                                @endif
                                Waiting is a position you can log.
                            </p>
                        </div>
                    </div>
                @endif

                {{-- ③ YOUR EDGE HERE — per-direction record in this regime (only once the sample is real) --}}
                @if (! $coldStart)
                    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Your edge here</span>
                            <span class="text-[11px] text-slate-400">{{ $m->regimeLabel ?? 'this regime' }}</span>
                        </div>
                        <p class="mt-1 text-xs leading-relaxed text-slate-500">
                            Your record trading {{ $c->symbol }} in {{ $m->regimeLabel ? strtolower($m->regimeLabel).' ' : '' }}conditions.
                        </p>

                        <div class="mt-4 space-y-3">
                            @foreach (['long' => 'Long', 'short' => 'Short'] as $key => $label)
                                @php
                                    $d = $m->byDirection[$key];
                                    $avgR = $d['avgR'];
                                    $rTone = $avgR === null ? 'text-slate-400' : ($avgR > 0 ? 'text-emerald-600' : ($avgR < 0 ? 'text-rose-600' : 'text-slate-600'));
                                    $barTone = $avgR === null ? 'bg-slate-200' : ($avgR >= 0 ? 'bg-emerald-400' : 'bg-rose-400');
                                    $barPct = $avgR === null ? 0 : max(4, min(100, (int) round(50 + $avgR * 50)));
                                @endphp
                                <div class="flex items-center gap-3">
                                    <span class="flex w-16 flex-none items-center gap-1.5 text-sm font-medium text-slate-700">
                                        <span @class(['h-2 w-2 rounded-full', 'bg-emerald-500' => $key === 'long', 'bg-rose-500' => $key === 'short'])></span>
                                        {{ $label }}
                                    </span>
                                    @if ($avgR !== null)
                                        <span class="w-14 flex-none font-mono text-sm font-semibold {{ $rTone }}">{{ ($avgR >= 0 ? '+' : '').number_format($avgR, 2) }}R</span>
                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-100">
                                            <div class="h-full rounded-full {{ $barTone }} transition-all" style="width: {{ $barPct }}%"></div>
                                        </div>
                                        <span class="w-16 flex-none text-right text-xs text-slate-400">{{ $d['n'] }} trade{{ $d['n'] === 1 ? '' : 's' }}</span>
                                    @elseif ($d['n'] > 0)
                                        <span class="flex-1 text-xs text-slate-400">{{ $d['n'] }} trade{{ $d['n'] === 1 ? '' : 's' }} · R not recorded</span>
                                    @else
                                        <span class="flex-1 text-xs text-slate-400">No trades in this regime yet</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            {{-- Side rail: the market (GPS) + what's worth watching --}}
            <div class="space-y-6">
                {{-- ① The market (GPS) --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">The market</span>
                        @if ($c->gps)<span class="text-[11px] text-slate-400">as of {{ $c->gps->asOf->format('H:i') }}</span>@endif
                    </div>

                    @if ($c->gps)
                        <div class="mt-2 text-sm font-semibold text-slate-900">{{ $c->gps->headline }}</div>
                        <p class="mt-1 text-xs leading-relaxed text-slate-500">{{ $c->gps->summary }}</p>

                        {{-- level ladder --}}
                        <div class="mt-4 space-y-1.5">
                            @if ($c->gps->callWall !== null)
                                <div class="flex items-center justify-between rounded-xl border border-rose-100 bg-rose-50/70 px-3 py-2">
                                    <span class="flex items-center gap-2 text-xs font-medium text-rose-600"><span class="h-1.5 w-1.5 rounded-full bg-rose-400"></span> Call wall</span>
                                    <span class="font-mono text-sm font-semibold text-slate-800">{{ number_format($c->gps->callWall, 2) }}</span>
                                </div>
                            @endif
                            @if ($c->gps->price !== null)
                                <div class="flex items-center justify-between rounded-xl bg-slate-900 px-3 py-2.5 shadow-sm">
                                    <span class="text-xs font-semibold uppercase tracking-wide text-slate-400">Price</span>
                                    <span class="font-mono text-base font-bold text-white">{{ number_format($c->gps->price, 2) }}</span>
                                </div>
                            @endif
                            @if ($c->gps->putWall !== null)
                                <div class="flex items-center justify-between rounded-xl border border-emerald-100 bg-emerald-50/70 px-3 py-2">
                                    <span class="flex items-center gap-2 text-xs font-medium text-emerald-600"><span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span> Put wall</span>
                                    <span class="font-mono text-sm font-semibold text-slate-800">{{ number_format($c->gps->putWall, 2) }}</span>
                                </div>
                            @endif
                        </div>

                        <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3 text-xs">
                            @if ($c->gps->maxPain !== null)
                                <span class="rounded-lg bg-slate-50 px-2.5 py-1 text-slate-600">Max pain <span class="font-semibold text-slate-800">{{ number_format($c->gps->maxPain, 2) }}</span></span>
                            @endif
                            @if ($c->gps->pcr !== null)
                                <span class="rounded-lg bg-slate-50 px-2.5 py-1 text-slate-600">PCR <span class="font-semibold text-slate-800">{{ number_format($c->gps->pcr, 2) }}</span></span>
                            @endif
                        </div>
                    @else
                        <div class="mt-4 flex flex-col items-center justify-center rounded-xl bg-slate-50 px-4 py-8 text-center">
                            <span class="text-2xl">📡</span>
                            <p class="mt-2 text-xs text-slate-400">No market-data capture for {{ $c->symbol }} yet.</p>
                        </div>
                    @endif
                </div>

                {{-- ④ Worth watching now (lightweight Active Setups, tier-gated) --}}
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">Worth watching now</div>
                    @if (! empty($c->setups))
                        <ul class="mt-3 divide-y divide-slate-100">
                            @foreach ($c->setups as $s)
                                <li class="flex items-center justify-between gap-2 py-2.5 first:pt-0 last:pb-0">
                                    <span class="flex items-center gap-2 text-sm font-medium text-slate-800">
                                        <span @class([
                                            'h-2 w-2 rounded-full',
                                            'bg-emerald-500' => $s->direction === 'bull',
                                            'bg-rose-500' => $s->direction === 'bear',
                                            'bg-slate-400' => $s->direction === 'neutral',
                                        ])></span>
                                        {{ $s->name }}
                                    </span>
                                    <span class="flex items-center gap-2">
                                        <span class="text-xs text-slate-400">{{ $dirLabel($s->direction) }}</span>
                                        <span class="rounded-md px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ring-1 {{ $tierClass[$s->tier] ?? 'bg-slate-50 text-slate-500 ring-slate-200' }}">
                                            {{ $s->tier === 'Validating' ? 'n='.$s->occurrences : $s->tier }}
                                        </span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="mt-3 text-xs leading-relaxed text-slate-400">No setups with enough history to surface yet. They appear here as patterns accumulate occurrences.</p>
                    @endif
                </div>
            </div>
        </div>

        {{-- Drill-downs --}}
        <div class="flex flex-wrap items-center gap-2 px-1">
            <a href="{{ route('oi-terminal') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:border-slate-300 hover:text-slate-900">OI terminal ›</a>
            <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:border-slate-300 hover:text-slate-900">Market watch ›</a>
        </div>
    @endif
</div>
