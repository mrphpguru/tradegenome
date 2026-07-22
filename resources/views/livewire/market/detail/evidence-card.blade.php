{{-- 6 · Evidence — factual evidence only. Never a verdict.

     ACTIVATED (Sprint 4): an aggregation over the Price Structure, Option Structure and Liquidity
     read models. LAYOUT UNCHANGED. Every label carries the fact behind it in the same string so
     the wording can be audited against the number. --}}
<x-market.panel
    title="Evidence"
    subtitle="What can actually be observed right now?"
    :meta="$ev->hasData ? ($ev->expiry ? 'Exp '.$ev->expiry.' · as of '.$ev->asOf : 'as of '.$ev->asOf) : 'Collecting...'"
>
    <dl class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
        <x-market.field label="Buyers" :value="$ev->buyers" wide />
        <x-market.field label="Sellers" :value="$ev->sellers" wide />
        <x-market.field label="Structure" :value="$ev->structure" wide />
        <x-market.field label="Options" :value="$ev->options" wide />
        <x-market.field label="Volatility" :value="$ev->volatility" wide />
        <x-market.field label="Confidence" :value="$ev->confidence" wide />
    </dl>
    <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
        Evidence is reported as fact. The reading is the trader's.
    </p>
</x-market.panel>
