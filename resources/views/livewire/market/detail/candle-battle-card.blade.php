{{-- 13 · Candle Battle — PREVIEW v2. Focus = page TF. Compare chips add 15M/5M/1M rows. --}}
<div>
    <x-market.panel
        title="Candle Battle"
        subtitle="Is live price action confirming the working bias?"
        meta="Preview · sample 11:00"
    >
        <div class="mb-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
            Preview — hardcoded sample. Not live market data. Compare does not change the chart.
        </div>

        <div class="flex items-baseline justify-between gap-3">
            <div>
                <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Working Bias</p>
                <p class="mt-0.5 text-[15px] font-semibold text-emerald-600 dark:text-emerald-400">{{ $bias }}</p>
            </div>
            <p class="text-[11px] text-gray-400 dark:text-gray-500">from Daily / 4H / 1H</p>
        </div>

        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
            <div class="flex items-baseline justify-between gap-3">
                <p class="text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Focus fight · {{ $focus['label'] }}</p>
                <p @class([
                    'text-[12px] font-medium',
                    'text-emerald-600 dark:text-emerald-400' => $focus['confirming'],
                    'text-rose-600 dark:text-rose-400' => ! $focus['confirming'],
                ])>{{ $focus['alignment'] }}</p>
            </div>
            <p @class([
                'mt-1 text-[15px] font-semibold tracking-tight',
                'text-emerald-600 dark:text-emerald-400' => $focus['confirming'],
                'text-rose-600 dark:text-rose-400' => ! $focus['confirming'],
            ])>{{ $focus['control'] }}</p>
            <p class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Control trend · {{ $focus['trend'] }}</p>

            <div class="mt-3 space-y-2">
                <div>
                    <div class="mb-1 flex items-baseline justify-between text-[11px] text-gray-500 dark:text-gray-400">
                        <span>Buyers</span>
                        <span class="tabular-nums">{{ $focus['buyersPct'] }}%</span>
                    </div>
                    <div class="h-1.5 w-full rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-1.5 rounded-full bg-emerald-500" style="width: {{ $focus['buyersPct'] }}%"></div>
                    </div>
                </div>
                <div>
                    <div class="mb-1 flex items-baseline justify-between text-[11px] text-gray-500 dark:text-gray-400">
                        <span>Sellers</span>
                        <span class="tabular-nums">{{ $focus['sellersPct'] }}%</span>
                    </div>
                    <div class="h-1.5 w-full rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-1.5 rounded-full bg-rose-500" style="width: {{ $focus['sellersPct'] }}%"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
            <p class="mb-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Compare</p>
            <div class="flex flex-wrap items-center gap-1">
                @foreach ($compareTfs as $tf => $lbl)
                    @php
                        $isFocus = $timeframe === $tf;
                        $isOn = $isFocus || in_array($tf, $compare, true);
                    @endphp
                    <button type="button" wire:click="toggleCompare('{{ $tf }}')" wire:loading.attr="disabled"
                        @class([
                            'cursor-pointer rounded-md border px-2 py-0.5 text-[11px] font-medium transition',
                            'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-500 dark:bg-primary-500/10 dark:text-primary-300' => $isOn,
                            'border-gray-200 text-gray-500 hover:border-primary-300 hover:text-primary-600 dark:border-gray-700 dark:text-gray-400' => ! $isOn,
                        ])>{{ $lbl }}@if ($isFocus)<span class="ml-1 text-[9px] uppercase tracking-wide opacity-70">focus</span>@endif</button>
                @endforeach
            </div>
            <p class="mt-1.5 text-[11px] text-gray-400 dark:text-gray-500">Add 5M then 1M when the higher fight confirms. Chart stays on {{ $focus['label'] }}.</p>
        </div>

        @if ($extras !== [])
            <div class="mt-3 divide-y divide-gray-100 rounded-lg border border-gray-200 dark:divide-gray-800 dark:border-gray-800">
                @foreach ($extras as $row)
                    <div class="flex items-baseline justify-between gap-3 px-3 py-2">
                        <div class="min-w-0">
                            <span class="text-[12px] font-semibold text-gray-900 dark:text-gray-100">{{ $row['label'] }}</span>
                            <span class="ml-2 text-[12px] text-gray-600 dark:text-gray-300">{{ $row['control'] }}</span>
                        </div>
                        <span @class([
                            'flex-none text-[12px] font-medium',
                            'text-emerald-600 dark:text-emerald-400' => $row['confirming'],
                            'text-rose-600 dark:text-rose-400' => ! $row['confirming'],
                        ])>{{ $row['alignment'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="mt-4 border-t border-gray-100 pt-3 dark:border-gray-800">
            <p class="mb-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-gray-400 dark:text-gray-500">Sequence · {{ $focus['label'] }}</p>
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
            <p class="text-[11px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Ladder</p>
            <p class="mt-0.5 text-[13px] font-medium text-gray-900 dark:text-gray-100">{{ $ladder }}</p>
        </div>
    </x-market.panel>
</div>
