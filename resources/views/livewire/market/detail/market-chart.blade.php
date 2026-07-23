{{-- 11 · Chart — the primary visual workspace. Live candlesticks (Sprint 8 foundation); overlays
     land later on the ChartOverlayRegistry seam. Canvas is JS-owned + wire:ignore. --}}
<div wire:poll.15s="tick">
    <x-market.panel title="Chart" subtitle="Price — {{ strtoupper($chart->timeframe) }}" flush>
        <x-slot:actions>
            <div class="flex items-center gap-1">
                @foreach ($timeframes as $tf)
                    <button type="button" wire:click="setTimeframe('{{ $tf }}')" wire:loading.attr="disabled"
                        @class([
                            'cursor-pointer rounded-md border px-2 py-0.5 text-[11px] font-medium transition',
                            'border-primary-500 bg-primary-50 text-primary-700 dark:border-primary-500 dark:bg-primary-500/10 dark:text-primary-300' => $tf === $chart->timeframe,
                            'border-gray-200 text-gray-500 hover:border-primary-300 hover:text-primary-600 dark:border-gray-700 dark:text-gray-400' => $tf !== $chart->timeframe,
                        ])>{{ strtoupper($tf) }}</button>
                @endforeach
            </div>
        </x-slot:actions>

        {{-- Responsive canvas box. lightweight-charts fills it and follows resizes via ResizeObserver. --}}
        <div class="relative aspect-[16/9] min-h-[300px] w-full overflow-hidden rounded-b-xl bg-white dark:bg-gray-900">
            {{-- Alpine auto-calls init() — do NOT add x-init="init()" (it would double-init). --}}
            <div wire:ignore class="absolute inset-0" x-data="marketDetailChart(@js($chart->toArray()))">
                <div x-ref="chart" class="h-full w-full"></div>

                {{-- Honest empty state — no invented candles while the warehouse has nothing. --}}
                <div x-show="!hasData" x-cloak
                     class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center gap-1 bg-gray-50 text-center dark:bg-gray-800/40">
                    <svg viewBox="0 0 24 24" class="h-7 w-7 text-gray-300 dark:text-gray-600" fill="none" aria-hidden="true">
                        <path d="M3 3v18h18M7 15l4-5 3 3 4-6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <p class="text-[13px] font-medium text-gray-400 dark:text-gray-500">Collecting price data…</p>
                    <p class="max-w-xs text-[11px] text-gray-400 dark:text-gray-600">No candles captured for this instrument yet.</p>
                </div>
            </div>
        </div>

        @if ($chart->hasData && $chart->asOf)
            <div class="border-t border-gray-100 px-4 py-2 text-right text-[11px] text-gray-400 dark:border-gray-800 dark:text-gray-500">
                as of {{ $chart->asOf }} IST · {{ $chart->instrument }}
            </div>
        @endif
    </x-market.panel>
</div>
