{{-- 9 · Timeline — replay of the session's important events. --}}
<x-market.panel title="Timeline" subtitle="What happened, and when?" meta="Collecting...">
    {{-- The rail is drawn empty rather than hidden, so the section reads as "nothing yet" and not
         as "broken". Event types are the reserved vocabulary from the spec. --}}
    <ol class="relative space-y-3 border-l border-gray-200 pl-4 dark:border-gray-800">
        @foreach (['Market Open', 'Structure Break', 'Liquidity Sweep', 'OI Migration', 'Volatility Expansion', 'Evidence Change'] as $event)
            <li class="relative">
                <span class="absolute -left-[21px] top-1.5 h-2 w-2 rounded-full border border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-900"></span>
                <div class="flex items-baseline justify-between gap-3">
                    <span class="text-[13px] text-gray-400 dark:text-gray-600">{{ $event }}</span>
                    <span class="text-[11px] tabular-nums text-gray-400 dark:text-gray-600">--</span>
                </div>
            </li>
        @endforeach
    </ol>
    <p class="mt-3 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
        Reserved event types. No events are recorded yet.
    </p>
</x-market.panel>
