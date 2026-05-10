@props(['strategy', 'stats', 'pnlSign' => '', 'pnlTone' => 'default', 'fmt' => null])

@php
    $f = $fmt ?? (static fn (string $v): string => rtrim(rtrim($v, '0'), '.') ?: '0');
    $active = $strategy->versions->firstWhere('is_active', true);

    $pnlText = match ($pnlTone) {
        'long'  => 'text-emerald-600',
        'short' => 'text-rose-600',
        default => 'text-slate-700',
    };
    $accentBar = match ($pnlTone) {
        'long'  => 'from-emerald-400 via-emerald-500 to-emerald-400',
        'short' => 'from-rose-400 via-rose-500 to-rose-400',
        default => 'from-primary-400 via-primary-500 to-primary-400',
    };

    $resolved = max(0, ($stats['winners'] ?? 0) + ($stats['losers'] ?? 0));
    $winRate  = $resolved > 0 ? round(($stats['winners'] / $resolved) * 100) : null;
@endphp

<a
    href="{{ route('strategies.show', $strategy) }}"
    wire:navigate
    class="group relative flex flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-md"
>
    <span class="absolute inset-x-0 top-0 h-px bg-gradient-to-r {{ $accentBar }} opacity-70"></span>

    <div class="flex items-start justify-between gap-4 p-5">
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2">
                @if ($active)
                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                        v{{ $active->version_number }}
                    </span>
                    @if ($active->timeframe)
                        <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-600">{{ $active->timeframe }}</span>
                    @endif
                @else
                    <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-100">
                        no active version
                    </span>
                @endif
            </div>
            <h3 class="mt-2 truncate text-base font-semibold tracking-tight text-slate-900 group-hover:text-primary-700">
                {{ $strategy->name }}
            </h3>
            @if ($strategy->description)
                <p class="mt-1 line-clamp-2 text-sm text-slate-500">{{ $strategy->description }}</p>
            @endif
        </div>

        <div class="text-right">
            <div class="text-2xl font-semibold tabular-nums leading-none {{ $pnlText }}">
                {{ $pnlSign.$f($stats['total_pnl']) }}
            </div>
            <p class="mt-1 text-[11px] font-medium uppercase tracking-wider text-slate-400">P&amp;L</p>
        </div>
    </div>

    <div class="grid grid-cols-3 divide-x divide-slate-100 border-t border-slate-100 bg-slate-50/40 text-center">
        <div class="px-3 py-3">
            <p class="text-sm font-semibold text-slate-900 tabular-nums">{{ $stats['total'] }}</p>
            <p class="text-[11px] uppercase tracking-wider text-slate-500">{{ \Illuminate\Support\Str::plural('Trade', $stats['total']) }}</p>
        </div>
        <div class="px-3 py-3">
            <p class="text-sm font-semibold tabular-nums {{ $stats['open'] > 0 ? 'text-primary-700' : 'text-slate-400' }}">
                {{ $stats['open'] }}
            </p>
            <p class="text-[11px] uppercase tracking-wider text-slate-500">Open</p>
        </div>
        <div class="px-3 py-3">
            <p class="text-sm font-semibold tabular-nums text-slate-900">
                {{ $winRate !== null ? $winRate.'%' : '—' }}
            </p>
            <p class="text-[11px] uppercase tracking-wider text-slate-500">Win Rate</p>
        </div>
    </div>

    <span class="pointer-events-none absolute right-4 top-1/2 hidden -translate-y-1/2 translate-x-2 text-primary-500 opacity-0 transition group-hover:translate-x-0 group-hover:opacity-100 sm:inline-block">
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
            <path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd" />
        </svg>
    </span>
</a>
