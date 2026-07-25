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

        {{-- PD-1 · TG-PS-001 · Price Position — the unconditional answer: where price sits relative
             to the nearest open demand (support, below) and supply (resistance, above). Supply is
             drawn on top and demand below, so the column reads top-to-bottom like the chart. --}}
        <div class="md:pl-6">
            <div class="mb-1 flex items-baseline justify-between">
                <h3 class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Price Position</h3>
                @if ($ps->spot)
                    <span class="text-[11px] tabular-nums text-gray-400 dark:text-gray-500">{{ $ps->spot }}</span>
                @endif
            </div>

            <div class="space-y-2">
                <div class="rounded-md bg-rose-50/60 px-2.5 py-1.5 dark:bg-rose-500/5">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-rose-600/90 dark:text-rose-400/90">Nearest Supply</span>
                        @if ($ps->nearestSupply)
                            <span class="rounded bg-white/70 px-1 text-[10px] text-rose-700/80 dark:bg-rose-500/10 dark:text-rose-300/80">{{ $ps->nearestSupply->type }}</span>
                        @endif
                    </div>
                    @if ($ps->nearestSupply)
                        <div class="mt-0.5 text-[13px] font-semibold tabular-nums text-gray-800 dark:text-gray-100">{{ $ps->nearestSupply->range }}</div>
                        <div class="text-[11px] text-rose-600/90 dark:text-rose-400/90">{{ $ps->nearestSupply->distance }}</div>
                    @else
                        <div class="mt-0.5 text-[13px] text-gray-400 dark:text-gray-500">No open supply zone</div>
                    @endif
                </div>

                <div class="rounded-md bg-emerald-50/60 px-2.5 py-1.5 dark:bg-emerald-500/5">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-emerald-600/90 dark:text-emerald-400/90">Nearest Demand</span>
                        @if ($ps->nearestDemand)
                            <span class="rounded bg-white/70 px-1 text-[10px] text-emerald-700/80 dark:bg-emerald-500/10 dark:text-emerald-300/80">{{ $ps->nearestDemand->type }}</span>
                        @endif
                    </div>
                    @if ($ps->nearestDemand)
                        <div class="mt-0.5 text-[13px] font-semibold tabular-nums text-gray-800 dark:text-gray-100">{{ $ps->nearestDemand->range }}</div>
                        <div class="text-[11px] text-emerald-600/90 dark:text-emerald-400/90">{{ $ps->nearestDemand->distance }}</div>
                    @else
                        <div class="mt-0.5 text-[13px] text-gray-400 dark:text-gray-500">No open demand zone</div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if ($ps->hasData)
        <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
            Trend is per timeframe; structure detail is 15-minute. Price Position is the nearest open
            demand and supply zone across the d1–m15 timeframes, measured from the last traded price.
        </p>
    @endif
</x-market.panel>
