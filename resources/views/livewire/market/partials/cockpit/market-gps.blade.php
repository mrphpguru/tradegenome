{{-- ① The market (GPS) — plain-English read + level ladder --}}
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
