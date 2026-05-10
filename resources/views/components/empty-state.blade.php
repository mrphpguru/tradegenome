@props(['title', 'description' => null, 'icon' => null])

<div {{ $attributes->class(['flex flex-col items-center justify-center px-6 py-16 text-center']) }}>
    <div class="mb-4 flex h-14 w-14 items-center justify-center rounded-2xl bg-primary-50 text-primary-600 ring-1 ring-primary-100">
        @if ($icon)
            {{ $icon }}
        @else
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                <path d="M3 7h18M3 12h18M3 17h12"/>
            </svg>
        @endif
    </div>
    <h3 class="text-base font-semibold text-slate-900">{{ $title }}</h3>
    @if ($description)
        <p class="mt-1 max-w-md text-sm text-slate-500">{{ $description }}</p>
    @endif
    @isset($action)
        <div class="mt-5">{{ $action }}</div>
    @endisset
</div>
