{{-- 11 · Chart — the primary visual workspace. Responsive placeholder panel in v1. --}}
<x-market.panel title="Chart" subtitle="The primary visual workspace" flush>
    <x-slot:actions>
        {{-- Reserved controls: inert in v1 so the toolbar's shape is settled now. --}}
        <div class="hidden items-center gap-1 sm:flex">
            @foreach (['1m', '5m', '15m', '1H', '1D'] as $tf)
                <span class="cursor-not-allowed rounded-md border border-gray-200 px-2 py-0.5 text-[11px] font-medium text-gray-300 dark:border-gray-700 dark:text-gray-600">{{ $tf }}</span>
            @endforeach
        </div>
    </x-slot:actions>

    {{-- Aspect-ratio box keeps the panel responsive without a fixed pixel height. --}}
    <div class="relative aspect-[16/9] min-h-[280px] w-full overflow-hidden rounded-b-xl bg-gray-50 dark:bg-gray-800/30">
        {{-- Faint grid so the area reads as a chart surface rather than a broken image. --}}
        <div class="absolute inset-0 opacity-[0.35] dark:opacity-20"
             style="background-image:linear-gradient(to right,rgb(156 163 175/.25) 1px,transparent 1px),linear-gradient(to bottom,rgb(156 163 175/.25) 1px,transparent 1px);background-size:56px 44px"></div>

        <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 text-center">
            <svg viewBox="0 0 24 24" class="h-7 w-7 text-gray-300 dark:text-gray-600" fill="none" aria-hidden="true">
                <path d="M3 3v18h18M7 15l4-5 3 3 4-6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <p class="text-[13px] font-medium text-gray-400 dark:text-gray-500">Chart not connected</p>
            <p class="max-w-xs text-[11px] text-gray-400 dark:text-gray-600">
                Reserved for the price chart with structure, liquidity and option overlays.
            </p>
        </div>
    </div>
</x-market.panel>
