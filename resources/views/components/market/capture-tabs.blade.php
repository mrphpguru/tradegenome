@props(['active' => null])

{{--
    Scrolling instrument strip for the Markets surface. Driven ENTIRELY by
    config('marketdata.capture.underlyings') — the single source of truth for what the
    warehouse captures. Add an underlying to that config and it appears here automatically;
    nothing is hardcoded. Grouped by the futures instrument type (FUTCOM = commodity,
    FUTSTK = stock, otherwise index). Each pill links to the per-instrument detail page.
--}}
@php
    $underlyings = config('marketdata.capture.underlyings', []);

    $groups = [];
    foreach ($underlyings as $u) {
        $name = $u['name'] ?? null;
        if ($name === null) {
            continue;
        }
        $group = match ($u['fut'][1] ?? '') {
            'FUTCOM' => 'Commodities',
            'FUTSTK' => 'Stocks',
            default  => 'Indices',
        };
        $groups[$group][] = $name;
    }

    // Stable, sensible order; only groups that actually have instruments render.
    $order = ['Indices', 'Commodities', 'Stocks'];
    $activeUpper = $active ? strtoupper($active) : null;
@endphp

<div {{ $attributes->merge(['class' => 'rounded-xl border border-slate-200 bg-white']) }}>
    <div class="flex items-stretch gap-6 overflow-x-auto px-4 py-3
                [scrollbar-width:thin] [&::-webkit-scrollbar]:h-1.5
                [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-slate-200">
        @foreach ($order as $group)
            @continue(empty($groups[$group]))
            <div class="flex shrink-0 items-center gap-2">
                <span class="shrink-0 text-[10px] font-semibold uppercase tracking-wide text-slate-400">{{ $group }}</span>
                <div class="flex items-center gap-1.5">
                    @foreach ($groups[$group] as $name)
                        @php($isActive = $activeUpper === strtoupper($name))
                        <a href="{{ route('markets.detail', $name) }}"
                           wire:navigate
                           @class([
                               'shrink-0 rounded-full border px-3 py-1 text-xs font-semibold transition',
                               'border-primary-500 bg-primary-50 text-primary-700' => $isActive,
                               'border-slate-200 bg-white text-slate-600 hover:border-primary-300 hover:bg-primary-50/50 hover:text-primary-700' => ! $isActive,
                           ])
                           @if ($isActive) aria-current="page" @endif>
                            {{ $name }}
                        </a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</div>
