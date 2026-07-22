{{-- 1 · Header — identify the market. Polls every 15s so price + freshness stay live. --}}
@php
    $up = $h->change !== null && $h->change > 0;
    $down = $h->change !== null && $h->change < 0;
    $sign = $up ? '+' : '';
@endphp
<div wire:poll.15s class="rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-gray-800 dark:bg-gray-900">
    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">

        {{-- Symbol + price + change --}}
        <div class="flex min-w-0 items-baseline gap-3">
            <h1 class="text-xl font-semibold tracking-tight text-gray-900 dark:text-gray-100">{{ $h->symbol }}</h1>

            <span @class([
                'text-lg font-semibold tabular-nums',
                'text-gray-900 dark:text-gray-100' => $h->hasData,
                'text-gray-400 dark:text-gray-600' => ! $h->hasData,
            ])>{{ $h->price !== null ? number_format($h->price, 2) : '--' }}</span>

            @if ($h->change !== null)
                <span @class([
                    'text-[13px] font-medium tabular-nums',
                    'text-emerald-600 dark:text-emerald-400' => $up,
                    'text-rose-600 dark:text-rose-400' => $down,
                    'text-gray-500 dark:text-gray-400' => ! $up && ! $down,
                ])>{{ $sign }}{{ number_format($h->change, 2) }} ({{ $sign }}{{ number_format($h->pctChange, 2) }}%)</span>
            @else
                <span class="text-[13px] font-medium tabular-nums text-gray-400 dark:text-gray-600">--</span>
            @endif
        </div>

        <div class="hidden h-8 w-px bg-gray-200 sm:block dark:bg-gray-800"></div>

        {{-- Identity + freshness --}}
        <div class="grid flex-1 grid-cols-2 gap-x-6 gap-y-2 sm:grid-cols-3">
            <x-market.stat label="Exchange" :value="$h->exchange" :sub="$h->expiryLabel ? 'Exp '.$h->expiryLabel : null" />
            <x-market.stat
                label="Last Updated"
                :value="$h->asOf?->timezone('Asia/Kolkata')->format('H:i:s')"
                :sub="$h->asOf?->diffForHumans(null, true).' ago'"
                placeholder="Collecting..." />
            <x-market.stat label="Market Status" :value="$h->hasData ? ($h->marketOpen ? 'Open' : 'Closed') : null" />
        </div>

        {{-- Session marker --}}
        @php
            [$dot, $ring, $text, $marker] = match (true) {
                $h->isLive              => ['bg-emerald-500', 'border-emerald-200 dark:border-emerald-800', 'text-emerald-700 dark:text-emerald-400', 'Live'],
                $h->marketOpen && $h->hasData => ['bg-amber-500', 'border-amber-200 dark:border-amber-800', 'text-amber-700 dark:text-amber-400', 'Delayed'],
                $h->hasData             => ['bg-gray-400', 'border-gray-200 dark:border-gray-700', 'text-gray-500 dark:text-gray-400', 'Closed'],
                default                 => ['bg-gray-300', 'border-gray-200 dark:border-gray-700', 'text-gray-400 dark:text-gray-500', 'Not connected'],
            };
        @endphp
        <span class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-medium {{ $ring }} {{ $text }}">
            <span class="h-1.5 w-1.5 rounded-full {{ $dot }} {{ $h->isLive ? 'animate-pulse' : '' }}"></span>
            {{ $marker }}
        </span>
    </div>
</div>
