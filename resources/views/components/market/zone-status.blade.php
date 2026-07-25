@props(['status'])

{{-- PD-1 · zone lifecycle badge. Fresh = untested (often higher-probability), Touched = price has
     already traded into it. Mitigated zones never reach here — they leave the nearest-open answer. --}}
<span @class([
    'rounded px-1 text-[9px] font-semibold uppercase tracking-wide',
    'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300' => $status === 'Fresh',
    'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' => $status === 'Touched',
])>{{ $status }}</span>
