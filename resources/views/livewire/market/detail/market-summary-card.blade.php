{{-- 2 · Market Summary — the 10-second overview.

     ACTIVATED (Sprint 5): a summary of summaries over the Evidence read model and the existing
     Market State Engine. LAYOUT UNCHANGED. Market State and Volatility come from an engine that
     only reads live data, so they are honestly blank outside market hours. --}}
<x-market.panel
    title="Market Summary"
    subtitle="What kind of market is this right now?"
    :meta="$ms->hasData ? 'as of '.$ms->asOf : 'Collecting...'"
>
    <dl class="divide-y divide-gray-100 dark:divide-gray-800">
        <x-market.field label="Market State" :value="$ms->marketState" />
        <x-market.field label="Structure Health" :value="$ms->structureHealth" />
        <x-market.field label="Option Health" :value="$ms->optionHealth" />
        <x-market.field label="Volatility" :value="$ms->volatility" />
    </dl>

    {{-- Overall health is the section's headline read, so it sits apart from the list. --}}
    <div class="mt-3 flex items-center justify-between rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-gray-800 dark:bg-gray-800/40">
        <span class="text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Overall Market Health</span>
        <span @class(['text-[15px] font-semibold', 'text-gray-900 dark:text-gray-100' => $ms->overallHealth, 'text-gray-400 dark:text-gray-600' => ! $ms->overallHealth])>{{ $ms->overallHealth ?? '--' }}</span>
    </div>
</x-market.panel>
