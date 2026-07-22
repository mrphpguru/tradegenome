{{--
    Market Detail — the frozen layout from docs/market/MARKET_PAGE_SPEC.md.

    Desktop-first: a 12-column grid at lg with an 8/4 split. The sidebar is sticky so the
    "should I care" sections stay in view while the evidence column scrolls. Below lg everything
    collapses to one column in spec order.

    Every child is a Livewire component so an engine can later make one section live — or poll —
    without touching the page or its siblings.
--}}
<div>

    {{-- 1 · Header — full width, sticks under the app chrome. The negative margins cancel exactly
         one level of the app-layout container padding (px-4 → sm:px-6 → lg:px-8) so it bleeds edge
         to edge, then re-pads. The page reuses that shared container — no extra wrapper — so its
         gutters/width stay uniform with every other admin page. --}}
    <div class="sticky top-0 z-20 -mx-4 mb-4 bg-gray-50/95 px-4 pb-3 pt-1 backdrop-blur sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8 dark:bg-gray-950/95">
        <livewire:market.detail.market-header :symbol="$symbol" :key="'hdr-'.$symbol" />
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">

        {{-- Evidence column --}}
        <div class="space-y-4 lg:col-span-8">
            <livewire:market.detail.price-structure-card :symbol="$symbol" :key="'ps-'.$symbol" />
            <livewire:market.detail.option-structure-card :symbol="$symbol" :key="'os-'.$symbol" />
            <livewire:market.detail.liquidity-card :symbol="$symbol" :key="'liq-'.$symbol" />
            <livewire:market.detail.evidence-card :symbol="$symbol" :key="'ev-'.$symbol" />
            <livewire:market.detail.market-chart :symbol="$symbol" :key="'chart-'.$symbol" />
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
        All values are placeholders; no engine is connected yet. Sections are fixed: future engines
        populate existing fields rather than adding new ones.
    </p>
</div>
