{{-- 8 · Risk — placeholder in v1 per the spec. Collapsed by default. --}}
<x-market.collapsible title="Risk" subtitle="What is the risk in this market?" meta="Not implemented">
    <dl class="divide-y divide-gray-100 dark:divide-gray-800">
        <x-market.field label="Volatility Risk" placeholder="Not implemented" />
        <x-market.field label="Trend Risk" placeholder="Not implemented" />
        <x-market.field label="Structure Risk" placeholder="Not implemented" />
        <x-market.field label="Liquidity Risk" placeholder="Not implemented" />
        <x-market.field label="Position Risk" placeholder="Not implemented" />
    </dl>
    <p class="mt-2 border-t border-gray-100 pt-2 text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
        Placeholder section. Fields are reserved by the spec so a risk engine populates them without
        the page changing shape.
    </p>
</x-market.collapsible>
