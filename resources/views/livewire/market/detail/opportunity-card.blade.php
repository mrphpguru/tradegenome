{{-- 7 · Opportunity — the current setup and what is still missing.

     ACTIVATED (Sprint 6): projects the existing OpportunityEngine (OE-1). LAYOUT UNCHANGED.
     Answers "is there a trade worth preparing for?", never "should I buy?" — there is no buy/sell
     field, and setup names are restricted to the five canonical opportunities. --}}
<x-market.panel
    title="Opportunity"
    subtitle="Is there a trade worth preparing for?"
    :meta="$op->asOf ? 'as of '.$op->asOf : 'Collecting...'"
>
    <div class="mb-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-gray-800 dark:bg-gray-800/40">
        <div class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Setup</div>
        <div @class(['mt-0.5 text-[15px] font-semibold', 'text-gray-900 dark:text-gray-100' => $op->qualified, 'text-gray-400 dark:text-gray-600' => ! $op->qualified])>{{ $op->setup }}</div>
    </div>

    <dl class="divide-y divide-gray-100 dark:divide-gray-800">
        <x-market.field label="Stage" :value="$op->stage" />
        <x-market.field label="Reliability" :value="$op->reliability" />
        <x-market.field label="Current Status" :value="$op->currentStatus" />
        <x-market.field label="Missing Evidence" :value="$op->missingEvidence" wide />
    </dl>
</x-market.panel>
