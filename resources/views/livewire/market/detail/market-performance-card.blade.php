{{-- 10 · My Performance — market intelligence against the trader's own record. --}}
<x-market.panel title="My Performance" subtitle="What is my record in this market?" meta="Collecting...">
    <div class="mb-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-gray-800 dark:bg-gray-800/40">
        <div class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Market Match</div>
        <div class="mt-0.5 text-[15px] font-semibold tabular-nums text-gray-400 dark:text-gray-600">--</div>
    </div>

    <dl class="divide-y divide-gray-100 dark:divide-gray-800">
        <x-market.field label="Win Rate" />
        <x-market.field label="Average R" />
        <x-market.field label="Trades" />
        <x-market.field label="Behaviour Score" />
    </dl>
</x-market.panel>
