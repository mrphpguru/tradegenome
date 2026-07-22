{{-- 5 · Liquidity — where the important liquidity sits.

     ACTIVATED (Sprint 3): values project LiquidityEngine::analyze() via LiquidityCardReadModel.
     LAYOUT UNCHANGED — same ladder, same fields, same order. The engine degrades honestly
     (NO_PRICE_DATA / WARMUP) and that passes straight through as placeholders. --}}
<x-market.panel
    title="Liquidity"
    subtitle="Where is the liquidity relative to price?"
    :meta="$lq->hasData ? 'as of '.$lq->asOf : ($lq->reason ?: 'Collecting...')"
>
    {{-- Above / below reads as a ladder, so it is laid out vertically around price. --}}
    <div class="mb-3 space-y-1.5">
        <div class="flex items-center justify-between rounded-lg border border-gray-200 px-3 py-2 dark:border-gray-800">
            <span class="text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Above Liquidity</span>
            <span @class(['text-[13px] font-medium tabular-nums', 'text-gray-900 dark:text-gray-100' => $lq->aboveLiquidity, 'text-gray-400 dark:text-gray-600' => ! $lq->aboveLiquidity])>{{ $lq->aboveLiquidity ?? '--' }}</span>
        </div>
        <div class="flex items-center justify-between rounded-lg border border-dashed border-gray-200 px-3 py-1.5 dark:border-gray-700">
            <span class="text-[11px] uppercase tracking-wide text-gray-400 dark:text-gray-500">Price</span>
            <span @class(['text-[13px] font-medium tabular-nums', 'text-gray-900 dark:text-gray-100' => $lq->price, 'text-gray-400 dark:text-gray-600' => ! $lq->price])>{{ $lq->price ?? '--' }}</span>
        </div>
        <div class="flex items-center justify-between rounded-lg border border-gray-200 px-3 py-2 dark:border-gray-800">
            <span class="text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Below Liquidity</span>
            <span @class(['text-[13px] font-medium tabular-nums', 'text-gray-900 dark:text-gray-100' => $lq->belowLiquidity, 'text-gray-400 dark:text-gray-600' => ! $lq->belowLiquidity])>{{ $lq->belowLiquidity ?? '--' }}</span>
        </div>
    </div>

    <dl class="divide-y divide-gray-100 dark:divide-gray-800">
        <x-market.field label="Nearest Pool" :value="$lq->nearestPool" />
        <x-market.field label="Distance" :value="$lq->distance" />
        <x-market.field label="Liquidity Strength" :value="$lq->strength" />
    </dl>

    @if ($lq->hasData)
        <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
            Levels, tiers and strengths are the Liquidity Engine's own scores. Nearest pool is
            whichever barrier price would reach first.
        </p>
    @endif
</x-market.panel>
