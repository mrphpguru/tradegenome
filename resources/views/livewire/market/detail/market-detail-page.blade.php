{{--
    Market Detail — the frozen layout from docs/market/MARKET_PAGE_SPEC.md.

    Desktop-first: a 12-column grid at lg with an 8/4 split. The sidebar is sticky so the
    "should I care" sections stay in view while the evidence column scrolls. Below lg everything
    collapses to one column in spec order.

    Every child is a Livewire component so an engine can later make one section live — or poll —
    without touching the page or its siblings.

    Note: do NOT nest Livewire `lazy` here. Lazy islands inside this full-page component left
    placeholder shells in the DOM (duplicate Chart) and often never finished heavy cards
    (Liquidity ~10s SmartAPI+migration) — the deferred request timed out. Engine memos on
    getCandles / classify / analyze / OptionChainMigration::asOf still collapse duplicate work
    within the single request.
--}}
<div>

    {{-- 1 · Header — full width, sticks under the app chrome. The negative margins cancel exactly
         one level of the app-layout container padding (px-4 → sm:px-6 → lg:px-8) so it bleeds edge
         to edge, then re-pads. The page reuses that shared container — no extra wrapper — so its
         gutters/width stay uniform with every other admin page. --}}
    <div class="sticky top-0 z-20 -mx-4 mb-4 bg-gray-50/95 px-4 pb-3 pt-1 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8 dark:bg-gray-950/95">
        <livewire:market.detail.market-header :symbol="$symbol" :key="'hdr-'.$symbol" />

        {{-- The page's ONE timeframe control (PD-1) — "Analysis Timeframe", in the header so it is
             reachable without scrolling. Sets the page timeframe every card (and the chart) reads. --}}
        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
            <span class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Analysis Timeframe</span>
            <div class="flex items-center gap-1">
                @foreach (\App\Livewire\Market\Detail\MarketDetailPage::TIMEFRAMES as $tf => $lbl)
                    <button type="button" wire:click="setTimeframe('{{ $tf }}')" wire:loading.attr="disabled"
                        @class([
                            'cursor-pointer rounded-md border px-2 py-0.5 text-[11px] font-medium transition',
                            'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-500 dark:bg-primary-500/10 dark:text-primary-300' => $timeframe === $tf,
                            'border-gray-200 text-gray-500 hover:border-primary-300 hover:text-primary-600 dark:border-gray-700 dark:text-gray-400' => $timeframe !== $tf,
                        ])>{{ $lbl }}</button>
                @endforeach
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">

        {{-- Evidence column --}}
        <div class="space-y-4 lg:col-span-8">
            <livewire:market.detail.price-structure-card :symbol="$symbol" :timeframe="$timeframe" :key="'ps-'.$symbol" />
            <livewire:market.detail.option-structure-card :symbol="$symbol" :key="'os-'.$symbol" />
            <livewire:market.detail.liquidity-card :symbol="$symbol" :key="'liq-'.$symbol" />
            <livewire:market.detail.evidence-card :symbol="$symbol" :key="'ev-'.$symbol" />
            <livewire:market.detail.market-chart :symbol="$symbol" :timeframe="$timeframe" :key="'chart-'.$symbol" />
            <livewire:market.detail.market-timeline :symbol="$symbol" :key="'tl-'.$symbol" />

            {{-- Collapsed by default, per the spec --}}
            <livewire:market.detail.risk-card :symbol="$symbol" :key="'risk-'.$symbol" />
            <livewire:market.detail.developer-facts-panel :symbol="$symbol" :key="'dev-'.$symbol" />
        </div>

        {{-- Decision sidebar — sticky on desktop only --}}
        <aside class="space-y-4 lg:col-span-4">
            <div class="space-y-4 lg:sticky lg:top-24">
                <livewire:market.detail.market-summary-card :symbol="$symbol" :key="'sum-'.$symbol" />
                <livewire:market.detail.opportunity-card :symbol="$symbol" :key="'opp-'.$symbol" />
                <livewire:market.detail.market-performance-card :symbol="$symbol" :key="'perf-'.$symbol" />
            </div>
        </aside>
    </div>

    {{-- The contract this page represents, stated on the page itself so it is not forgotten. --}}
    <p class="mt-5 text-[11px] leading-relaxed text-gray-400 dark:text-gray-600">
        Layout v1 — structure frozen per <span class="font-mono">docs/market/MARKET_PAGE_SPEC.md</span>.
        8 of 12 sections are live, reading their engine's stored facts (Header, Market Summary, Price
        Structure, Option Structure, Liquidity, Evidence, Opportunity, Chart). Risk, Timeline, My
        Performance and Developer Facts remain V1 placeholders. Sections are fixed: future engines
        populate existing fields rather than adding new ones.
    </p>
</div>
