{{-- 13 · Candle Battle — PREVIEW. Hardcoded sample. No engine, no bars, no poll. --}}
<div>
    <x-market.panel
        title="Candle Battle"
        subtitle="Is live price action confirming the working bias?"
        meta="Preview · sample 09:15–09:24"
    >
        <div class="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
            Preview — hardcoded sample. Not live market data.
        </div>

        <div class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-3 sm:divide-x sm:divide-gray-100 dark:sm:divide-gray-800">
            <div class="sm:pr-6">
                <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Execution</p>
                <p class="mt-0.5 text-[14px] font-semibold text-gray-900 dark:text-gray-100">{{ $tfLabel }}</p>
                <p class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">{{ strtoupper($symbol) }} · page timeframe</p>
            </div>
            <div class="sm:px-6">
                <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Working Bias</p>
                <p class="mt-0.5 text-[14px] font-semibold text-emerald-600 dark:text-emerald-400">{{ $bias }}</p>
            </div>
            <div class="sm:pl-6">
                <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Bias Alignment</p>
                <p class="mt-0.5 text-[14px] font-semibold text-emerald-600 dark:text-emerald-400">{{ $alignment }}</p>
            </div>
        </div>

        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
            <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Control</p>
            <p class="mt-1 text-[15px] font-semibold tracking-tight text-emerald-600 dark:text-emerald-400">{{ $control }}</p>
            <p class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Control trend · {{ $controlTrend }}</p>

            <div class="mt-3 space-y-2">
                <div>
                    <div class="mb-1 flex items-baseline justify-between text-[11px] text-gray-500 dark:text-gray-400">
                        <span>Buyers</span>
                        <span class="tabular-nums">{{ $buyersPct }}%</span>
                    </div>
                    <div class="h-1.5 w-full rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-1.5 rounded-full bg-emerald-500" style="width: {{ $buyersPct }}%"></div>
                    </div>
                </div>
                <div>
                    <div class="mb-1 flex items-baseline justify-between text-[11px] text-gray-500 dark:text-gray-400">
                        <span>Sellers</span>
                        <span class="tabular-nums">{{ $sellersPct }}%</span>
                    </div>
                    <div class="h-1.5 w-full rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-1.5 rounded-full bg-rose-500" style="width: {{ $sellersPct }}%"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
            <p class="mb-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Sequence</p>
            <ol class="relative space-y-1.5 border-l border-gray-200 pl-4 dark:border-gray-800">
                @foreach ($observations as $i => $row)
                    <li class="relative">
                        <span @class([
                            'absolute -left-[21px] top-1.5 h-2 w-2 rounded-full border',
                            'border-emerald-500 bg-emerald-500' => $i === count($observations) - 1,
                            'border-gray-300 bg-white dark:border-gray-600 dark:bg-gray-900' => $i !== count($observations) - 1,
                        ])></span>
                        <div class="flex items-baseline justify-between gap-3">
                            <span @class([
                                'text-[13px]',
                                'font-medium text-gray-900 dark:text-gray-100' => $i === count($observations) - 1,
                                'text-gray-600 dark:text-gray-300' => $i !== count($observations) - 1,
                            ])>{{ $row['text'] }}</span>
                            <span class="text-[11px] tabular-nums text-gray-400 dark:text-gray-500">{{ $row['time'] }}</span>
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>

        <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 dark:border-gray-800 dark:bg-gray-800/40">
            <p class="text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Alignment</p>
            <p class="mt-0.5 text-[13px] font-medium text-gray-900 dark:text-gray-100">{{ $alignmentLine }}</p>
        </div>

        <div class="mt-3">
            <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Key observations</p>
            <ul class="space-y-1">
                @foreach ($notes as $note)
                    <li class="flex gap-2 text-[13px] text-gray-600 dark:text-gray-300">
                        <span class="mt-1.5 h-1 w-1 flex-none rounded-full bg-gray-400 dark:bg-gray-500"></span>
                        <span>{{ $note }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    </x-market.panel>
</div>
