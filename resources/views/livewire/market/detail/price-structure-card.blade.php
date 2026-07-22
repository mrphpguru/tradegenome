{{-- 3 · Price Structure — what price is doing. Three sub-cards per the spec. --}}
<x-market.panel
    title="Price Structure"
    subtitle="What is price doing?"
    :meta="$ps->hasData ? 'as of '.$ps->asOf : 'Collecting...'"
>
    <div class="grid grid-cols-1 gap-x-6 gap-y-4 md:grid-cols-3 md:divide-x md:divide-gray-100 dark:md:divide-gray-800">

        <div class="md:pr-6">
            <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Trend</h3>
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                <x-market.field label="Daily" :value="$ps->trends['d1'] ?? null" />
                <x-market.field label="4 Hour" :value="$ps->trends['h4'] ?? null" />
                <x-market.field label="1 Hour" :value="$ps->trends['h1'] ?? null" />
                <x-market.field label="15 Minute" :value="$ps->trends['m15'] ?? null" />
            </dl>
        </div>

        <div class="md:px-6">
            <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Structure</h3>
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                <x-market.field label="Latest Swing" :value="$ps->latestSwing" />
                <x-market.field label="BOS" :value="$ps->bos" />
                <x-market.field label="CHoCH" :value="$ps->choch" />
                <x-market.field label="Trend Strength" :value="$ps->trendStrength" />
            </dl>
        </div>

        <div class="md:pl-6">
            <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Smart Money</h3>
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                <x-market.field label="Active FVG" :value="$ps->activeFvg" />
                <x-market.field label="Filled FVG" :value="$ps->filledFvg" />
                <x-market.field label="Active Order Block" :value="$ps->activeOrderBlock" />
                <x-market.field label="Mitigated Order Block" :value="$ps->mitigatedOrderBlock" />
            </dl>
        </div>
    </div>

    @if ($ps->hasData)
        <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
            Structure and smart-money figures are 15-minute; trend is per timeframe. Counts are
            facts in the store, not a rating.
        </p>
    @endif
</x-market.panel>
