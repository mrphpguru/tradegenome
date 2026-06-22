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
