{{--
    The card shell every Market Detail section sits in. One place to change section chrome —
    border, radius, header weight, spacing — so all twelve sections stay identical for free.

    @param string      $title
    @param string|null $subtitle   the trader question this section answers
    @param string|null $meta       right-aligned status (e.g. "Collecting...")
    @param bool        $flush      drop body padding (charts, tables that manage their own)
--}}
@props([
    'title',
    'subtitle' => null,
    'meta' => null,
    'flush' => false,
])

<section {{ $attributes->merge(['class' => 'rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900']) }}>
    <header class="flex items-start justify-between gap-3 border-b border-gray-100 px-4 py-3 dark:border-gray-800">
        <div class="min-w-0">
            <h2 class="text-[13px] font-semibold leading-tight tracking-tight text-gray-900 dark:text-gray-100">
                {{ $title }}
            </h2>
            @if ($subtitle)
                <p class="mt-0.5 text-[11px] leading-tight text-gray-500 dark:text-gray-400">{{ $subtitle }}</p>
            @endif
        </div>

        @if ($meta || isset($actions))
            <div class="flex flex-none items-center gap-2">
                @isset($actions){{ $actions }}@endisset
                @if ($meta)
                    <span class="whitespace-nowrap text-[11px] tabular-nums text-gray-400 dark:text-gray-500">{{ $meta }}</span>
                @endif
            </div>
        @endif
    </header>

    <div @class(['px-4 py-3' => ! $flush])>
        {{ $slot }}
    </div>
</section>
