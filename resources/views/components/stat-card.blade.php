@props([
    'label',
    'value',
    'meta'  => null,
    'tone'  => 'default',
    'icon'  => null,
    'delta' => null,
])

@php
    $iconWrap = match ($tone) {
        'long', 'success' => 'bg-emerald-50 text-emerald-600 ring-emerald-100',
        'short', 'danger' => 'bg-rose-50 text-rose-600 ring-rose-100',
        'accent'          => 'bg-primary-50 text-primary-600 ring-primary-100',
        default           => 'bg-slate-50 text-slate-500 ring-slate-100',
    };

    $valueClasses = match ($tone) {
        'long', 'success' => 'text-emerald-700',
        'short', 'danger' => 'text-rose-700',
        'accent'          => 'text-primary-700',
        default           => 'text-slate-900',
    };

    $accentBar = match ($tone) {
        'long', 'success' => 'from-emerald-500/0 via-emerald-500/40 to-emerald-500/0',
        'short', 'danger' => 'from-rose-500/0 via-rose-500/40 to-rose-500/0',
        'accent'          => 'from-primary-500/0 via-primary-500/40 to-primary-500/0',
        default           => 'from-slate-300/0 via-slate-300/40 to-slate-300/0',
    };

    $defaultIcon = '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 17l5-5 4 4 8-9M14 7h6v6"/>';
@endphp

<div class="group relative overflow-hidden rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-slate-300 hover:shadow-md">
    <span class="absolute inset-x-0 top-0 h-px bg-gradient-to-r {{ $accentBar }}"></span>

    <div class="flex items-start justify-between gap-3">
        <div class="space-y-1">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">{{ $label }}</p>
            <p class="text-3xl font-semibold leading-none tracking-tight {{ $valueClasses }}">{{ $value }}</p>
        </div>
        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ring-1 {{ $iconWrap }}">
            @if ($icon)
                {{ $icon }}
            @else
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-5 w-5">
                    {!! $defaultIcon !!}
                </svg>
            @endif
        </span>
    </div>

    @if ($delta || $meta)
        <div class="mt-4 flex items-center gap-2 text-xs">
            @if ($delta)
                <span class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">
                    {{ $delta }}
                </span>
            @endif
            @if ($meta)
                <span class="text-slate-500">{{ $meta }}</span>
            @endif
        </div>
    @endif
</div>
