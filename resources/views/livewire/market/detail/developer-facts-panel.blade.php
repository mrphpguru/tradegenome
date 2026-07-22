{{-- 12 · Developer Facts — internal validation surface. Collapsed by default. --}}
<x-market.collapsible title="Developer Facts" subtitle="Internal validation — not a trader surface" meta="No engines connected">
    <div class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
        @foreach (['Structure Facts', 'Option Facts', 'Liquidity Facts', 'Evidence Facts'] as $group)
            <div>
                <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">{{ $group }}</h3>
                <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                    <x-market.field label="Count" />
                    <x-market.field label="Latest" placeholder="Collecting..." />
                </dl>
            </div>
        @endforeach
    </div>

    <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
        <h3 class="mb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Engine Status</h3>
        <dl class="divide-y divide-gray-100 dark:divide-gray-800">
            @foreach (['Price Structure', 'Option Structure', 'Liquidity', 'Evidence', 'Opportunity'] as $engine)
                <x-market.field :label="$engine" placeholder="Not connected" />
            @endforeach
        </dl>
    </div>
</x-market.collapsible>
