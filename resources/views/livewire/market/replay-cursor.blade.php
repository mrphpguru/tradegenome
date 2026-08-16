{{-- Deliberately plain: this proves the cursor drives the reads, it is not the replay product UI. --}}
<div class="space-y-6" wire:poll.30s="tick">

    <div>
        <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">Replay Cursor</h2>
        <p class="text-sm text-slate-500 dark:text-slate-400">
            One UTC cursor. Every read below is taken through PointInTimeMarketData at that instant.
        </p>
    </div>

    @if ($error)
        <div class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200">
            {{ $error }}
        </div>
    @endif

    {{-- Create --}}
    <div class="rounded-lg border border-slate-200 p-4 dark:border-slate-700">
        <div class="flex flex-wrap items-end gap-3">
            <label class="text-sm">
                <span class="block text-slate-600 dark:text-slate-300">Date (IST)</span>
                <input type="date" wire:model="date" class="mt-1 rounded border-slate-300 text-sm dark:bg-slate-800">
            </label>
            <label class="text-sm">
                <span class="block text-slate-600 dark:text-slate-300">Time (IST)</span>
                <input type="time" wire:model="time" class="mt-1 rounded border-slate-300 text-sm dark:bg-slate-800">
            </label>
            <label class="text-sm">
                <span class="block text-slate-600 dark:text-slate-300">Universe</span>
                <input type="text" wire:model="universe" class="mt-1 rounded border-slate-300 text-sm dark:bg-slate-800">
            </label>
            <label class="text-sm">
                <span class="block text-slate-600 dark:text-slate-300">Symbol</span>
                <input type="text" wire:model="symbol" class="mt-1 rounded border-slate-300 text-sm dark:bg-slate-800">
            </label>
            <button wire:click="createContext"
                    class="rounded bg-slate-900 px-3 py-2 text-sm font-medium text-white dark:bg-slate-100 dark:text-slate-900">
                Create replay context
            </button>
        </div>
    </div>

    {{-- Cursor state --}}
    <div class="rounded-lg border border-slate-200 p-4 dark:border-slate-700">
        @if ($context)
            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                <div>
                    <dt class="text-slate-500 dark:text-slate-400">Mode</dt>
                    <dd class="font-mono font-semibold" data-testid="mode">{{ $context->mode->value }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 dark:text-slate-400">Cursor (UTC)</dt>
                    <dd class="font-mono" data-testid="cursor-utc">{{ $context->cursor()->format('Y-m-d H:i:s') }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 dark:text-slate-400">Cursor (IST)</dt>
                    <dd class="font-mono">{{ $context->cursor()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s') }}</dd>
                </div>
                <div>
                    <dt class="text-slate-500 dark:text-slate-400">Context / version</dt>
                    <dd class="font-mono">#{{ $context->id ?? '—' }} v{{ $context->version }}</dd>
                </div>
            </dl>
        @else
            <p class="text-sm text-slate-500 dark:text-slate-400">No context bound.</p>
        @endif
    </div>

    {{-- Movement --}}
    <div class="flex flex-wrap gap-2">
        <button wire:click="stepDays(-1)" class="rounded border px-3 py-1.5 text-sm dark:border-slate-600">&laquo; Day</button>
        <button wire:click="stepMinutes(-1)" class="rounded border px-3 py-1.5 text-sm dark:border-slate-600">&lsaquo; Minute</button>
        <button wire:click="stepMinutes(1)" class="rounded border px-3 py-1.5 text-sm dark:border-slate-600">Minute &rsaquo;</button>
        <button wire:click="stepDays(1)" class="rounded border px-3 py-1.5 text-sm dark:border-slate-600">Day &raquo;</button>
    </div>

    {{-- What was visible at the cursor --}}
    <div class="rounded-lg border border-slate-200 p-4 dark:border-slate-700">
        <h3 class="mb-2 text-sm font-semibold text-slate-700 dark:text-slate-200">
            {{ $symbol }} · {{ $timeframe }} — visible at cursor
        </h3>

        @if ($chart && $chart->hasData)
            <p class="text-sm">
                Bars visible: <span class="font-mono font-semibold" data-testid="bar-count">{{ $barCount }}</span>
                @if ($chart->lastBarTime)
                    · last bar
                    <span class="font-mono" data-testid="last-bar">
                        {{ \Carbon\CarbonImmutable::createFromTimestamp($chart->lastBarTime, 'UTC')->format('Y-m-d H:i') }} UTC
                    </span>
                @endif
            </p>
        @else
            <p class="text-sm text-slate-500 dark:text-slate-400" data-testid="no-data">
                No canonical bars visible at this cursor.
            </p>
        @endif
    </div>
</div>
