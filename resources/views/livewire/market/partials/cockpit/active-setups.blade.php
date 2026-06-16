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
