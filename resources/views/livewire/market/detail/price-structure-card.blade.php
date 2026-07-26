{{-- 3 · Price Structure — what price is doing. Three sub-cards per the spec.

     x-data (card scope): card ⇄ chart wiring. `focus(side)` emits 'zone-focus' (the chart pulses the
     matching band); the window listener lights the card row. `goChart()` smooth-scrolls to the chart
     section — so the card is the index into the chart, and the highlight is actually visible when the
     chart is below the fold. Clicking a Price Position row does both: scroll + pulse. --}}
<x-market.panel
    title="Price Structure"
    :subtitle="'Viewing: '.$ps->timeframeLabel"
    :meta="$ps->hasData ? 'as of '.$ps->asOf : 'Collecting...'"
    x-data="{ focused: null, _t: null,
        focus(side) { window.dispatchEvent(new CustomEvent('zone-focus', { detail: { side } })); },
        goChart() { document.getElementById('market-chart-section')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); } }"
    x-on:zone-focus.window="focused = $event.detail.side; clearTimeout(_t); _t = setTimeout(() => focused = null, 1600)"
>
    <x-slot:actions>
        <button type="button" @click="goChart()"
            class="inline-flex items-center gap-1 rounded-md border border-gray-200 px-2 py-0.5 text-[11px] font-medium text-gray-500 transition hover:border-primary-300 hover:text-primary-600 dark:border-gray-700 dark:text-gray-400 dark:hover:border-primary-500/40 dark:hover:text-primary-300">
            View on chart
            <svg viewBox="0 0 24 24" class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12l7 7 7-7" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </button>
    </x-slot:actions>

    <div class="grid grid-cols-1 gap-x-6 gap-y-4 md:grid-cols-3 md:divide-x md:divide-gray-100 dark:md:divide-gray-800">

        {{-- PD-1 · Higher Timeframe Alignment — the fixed d1/h4/h1 context reading (does NOT follow
             the page timeframe), plus Current Structure = the direction of the SELECTED timeframe. --}}
        <div class="md:pr-6">
            <h3 class="mb-1.5 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Higher Timeframe Alignment</h3>
            <dl class="space-y-1">
                @foreach (['d1' => 'Daily', 'h4' => '4 Hour', 'h1' => '1 Hour'] as $tf => $lbl)
                    @php $dir = $ps->trends[$tf] ?? null; @endphp
                    <div class="flex items-center justify-between">
                        <dt class="text-[13px] text-gray-600 dark:text-gray-300">{{ $lbl }}</dt>
                        <dd class="flex items-center gap-1.5">
                            <span @class([
                                'inline-block h-2 w-2 rounded-full',
                                'bg-emerald-500' => $dir === 'Bullish',
                                'bg-rose-500' => $dir === 'Bearish',
                                'bg-gray-300 dark:bg-gray-600' => $dir === null,
                            ])></span>
                            <span @class([
                                'text-[12px]',
                                'text-emerald-600 dark:text-emerald-400' => $dir === 'Bullish',
                                'text-rose-600 dark:text-rose-400' => $dir === 'Bearish',
                                'text-gray-400 dark:text-gray-500' => $dir === null,
                            ])>{{ $dir ?? '—' }}</span>
                        </dd>
                    </div>
                @endforeach
            </dl>

            <div class="mt-3 border-t border-gray-100 pt-2 dark:border-gray-800">
                <h4 class="text-[10px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">Current Structure ({{ $ps->timeframeLabel }})</h4>
                <div @class([
                    'text-[14px] font-semibold',
                    'text-emerald-600 dark:text-emerald-400' => $ps->currentStructure === 'Bullish',
                    'text-rose-600 dark:text-rose-400' => $ps->currentStructure === 'Bearish',
                    'text-gray-400 dark:text-gray-500' => $ps->currentStructure === null,
                ])>{{ $ps->currentStructure ?? '—' }}</div>
            </div>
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
             drawn on top and demand below, so the column reads top-to-bottom like the chart.
             Clicking a row scrolls to the chart and pulses the matching band (card scope, above). --}}
        <div class="md:pl-6">
            <div class="mb-1 flex items-baseline justify-between">
                <h3 class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Price Position</h3>
                @if ($ps->spot)
                    <span class="text-[11px] tabular-nums text-gray-400 dark:text-gray-500">{{ $ps->spot }}</span>
                @endif
            </div>

            {{-- Bias annotation (TG-PS-002) — leans the reading toward a side, never gates the pair. --}}
            @if ($ps->bias?->favors)
                <p class="mb-1.5 text-[11px] text-gray-500 dark:text-gray-400">
                    Bias favors
                    <span @class([
                        'font-medium',
                        'text-emerald-600 dark:text-emerald-400' => $ps->bias->favors === 'Demand',
                        'text-rose-600 dark:text-rose-400' => $ps->bias->favors === 'Supply',
                    ])>{{ $ps->bias->favors }}</span>
                </p>
            @endif

            <div class="space-y-2">
                <div @click="focus('supply'); goChart()"
                    x-bind:class="focused === 'supply' && 'ring-2 ring-rose-400 dark:ring-rose-400'"
                    @class([
                    'cursor-pointer rounded-md bg-rose-50/60 px-2.5 py-1.5 transition dark:bg-rose-500/5',
                    'ring-1 ring-rose-300 dark:ring-rose-500/40' => $ps->nearestSupply?->closer,
                ])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-rose-600/90 dark:text-rose-400/90">
                            Nearest Supply
                            @if ($ps->nearestSupply?->closer)
                                <span class="ml-1 rounded bg-rose-100 px-1 text-[9px] font-semibold uppercase text-rose-700 dark:bg-rose-500/20 dark:text-rose-300">Closest</span>
                            @endif
                        </span>
                        @if ($ps->nearestSupply)
                            <span class="whitespace-nowrap rounded bg-white/70 px-1 text-[10px] text-rose-700/80 dark:bg-rose-500/10 dark:text-rose-300/80">{{ $ps->nearestSupply->type }}</span>
                        @endif
                    </div>
                    @if ($ps->nearestSupply)
                        <div class="mt-0.5 flex items-baseline justify-between gap-2">
                            <span class="text-[13px] font-semibold tabular-nums text-gray-800 dark:text-gray-100">{{ $ps->nearestSupply->range }}</span>
                            <x-market.zone-status :status="$ps->nearestSupply->status" />
                        </div>
                        <div class="text-[11px] text-rose-600/90 dark:text-rose-400/90">{{ $ps->nearestSupply->distance }}</div>
                    @else
                        <div class="mt-0.5 text-[13px] text-gray-400 dark:text-gray-500">No open supply zone</div>
                    @endif
                </div>

                <div @click="focus('demand'); goChart()"
                    x-bind:class="focused === 'demand' && 'ring-2 ring-emerald-400 dark:ring-emerald-400'"
                    @class([
                    'cursor-pointer rounded-md bg-emerald-50/60 px-2.5 py-1.5 transition dark:bg-emerald-500/5',
                    'ring-1 ring-emerald-300 dark:ring-emerald-500/40' => $ps->nearestDemand?->closer,
                ])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-emerald-600/90 dark:text-emerald-400/90">
                            Nearest Demand
                            @if ($ps->nearestDemand?->closer)
                                <span class="ml-1 rounded bg-emerald-100 px-1 text-[9px] font-semibold uppercase text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">Closest</span>
                            @endif
                        </span>
                        @if ($ps->nearestDemand)
                            <span class="whitespace-nowrap rounded bg-white/70 px-1 text-[10px] text-emerald-700/80 dark:bg-emerald-500/10 dark:text-emerald-300/80">{{ $ps->nearestDemand->type }}</span>
                        @endif
                    </div>
                    @if ($ps->nearestDemand)
                        <div class="mt-0.5 flex items-baseline justify-between gap-2">
                            <span class="text-[13px] font-semibold tabular-nums text-gray-800 dark:text-gray-100">{{ $ps->nearestDemand->range }}</span>
                            <x-market.zone-status :status="$ps->nearestDemand->status" />
                        </div>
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
            Higher Timeframe Alignment is the fixed d1/h4/h1 context. Everything else — Current
            Structure, swings, BOS/CHoCH, and Price Position — is the {{ $ps->timeframeLabel }}
            selected on the chart, measured from the last traded price.
        </p>
    @endif
</x-market.panel>
