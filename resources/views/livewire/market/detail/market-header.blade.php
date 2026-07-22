{{-- 1 · Header — identify the market. --}}
<div class="rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-gray-800 dark:bg-gray-900">
    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">

        {{-- Symbol + price --}}
        <div class="flex min-w-0 items-baseline gap-3">
            <h1 class="text-xl font-semibold tracking-tight text-gray-900 dark:text-gray-100">{{ $symbol }}</h1>
            <span class="text-lg font-semibold tabular-nums text-gray-400 dark:text-gray-600">--</span>
            <span class="text-[13px] font-medium tabular-nums text-gray-400 dark:text-gray-600">--</span>
        </div>

        <div class="hidden h-8 w-px bg-gray-200 sm:block dark:bg-gray-800"></div>

        {{-- Identity + freshness --}}
        <div class="grid flex-1 grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-3">
            <x-market.stat label="Exchange" />
            <x-market.stat label="Last Updated" placeholder="Collecting..." />
            <x-market.stat label="Market Status" />
        </div>

        {{-- Session marker — neutral until a feed says otherwise --}}
        <span class="inline-flex items-center gap-1.5 rounded-full border border-gray-200 px-2.5 py-1 text-[11px] font-medium text-gray-400 dark:border-gray-700 dark:text-gray-500">
            <span class="h-1.5 w-1.5 rounded-full bg-gray-300 dark:bg-gray-600"></span>
            Not connected
        </span>
    </div>
</div>
