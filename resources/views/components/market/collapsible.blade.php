{{--
    Panel variant that collapses. Risk and Developer Facts are collapsed by default per the spec;
    Alpine holds the open state locally so toggling never round-trips to the server.

    @param string      $title
    @param string|null $subtitle
    @param string|null $meta
    @param bool        $open   default closed
--}}
@props([
    'title',
    'subtitle' => null,
    'meta' => null,
    'open' => false,
])

<section
    x-data="{ open: @js($open) }"
    {{ $attributes->merge(['class' => 'rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900']) }}
>
    <button
        type="button"
        x-on:click="open = ! open"
        :aria-expanded="open ? 'true' : 'false'"
        class="flex w-full items-start justify-between gap-3 px-4 py-3 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400"
    >
        <div class="min-w-0">
            <h2 class="flex items-center gap-1.5 text-[13px] font-semibold leading-tight tracking-tight text-gray-900 dark:text-gray-100">
                <svg viewBox="0 0 20 20" class="h-3.5 w-3.5 flex-none text-gray-400 transition-transform duration-150"
                     :class="open && 'rotate-90'" fill="none" aria-hidden="true">
                    <path d="M7 5l5 5-5 5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                {{ $title }}
            </h2>
            @if ($subtitle)
                <p class="mt-0.5 pl-5 text-[11px] leading-tight text-gray-500 dark:text-gray-400">{{ $subtitle }}</p>
            @endif
        </div>
        @if ($meta)
            <span class="flex-none whitespace-nowrap text-[11px] tabular-nums text-gray-400 dark:text-gray-500">{{ $meta }}</span>
        @endif
    </button>

    <div x-show="open" x-cloak class="border-t border-gray-100 px-4 py-3 dark:border-gray-800">
        {{ $slot }}
    </div>
</section>
