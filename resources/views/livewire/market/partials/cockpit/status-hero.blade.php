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
