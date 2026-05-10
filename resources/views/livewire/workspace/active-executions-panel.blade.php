@php
    $fmt = static fn (?string $v): string => $v === null ? '-' : (rtrim(rtrim($v, '0'), '.') ?: '0');
@endphp

<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Active Executions</h2>
            <p class="text-xs text-slate-500">Live positions that may need action</p>
        </div>
        <a href="{{ route('executions.index', ['status' => 'open']) }}" wire:navigate class="text-sm font-semibold text-primary-600 hover:text-primary-700">View all</a>
    </header>

    @if ($executions->isEmpty())
        <div class="px-5 py-8 text-center">
            <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-400">
                <i class="fas fa-bolt"></i>
            </div>
            <p class="mt-3 text-sm font-semibold text-slate-800">No live executions</p>
            <p class="mt-1 text-sm text-slate-500">Open a planned trade or start a new execution when the setup triggers.</p>
            <a href="{{ route('executions.create') }}" wire:navigate class="mt-4 inline-flex items-center gap-2 rounded-lg bg-primary-600 px-3 py-2 text-sm font-semibold text-white hover:bg-primary-700">
                <i class="fas fa-plus text-xs"></i>
                Start Execution
            </a>
        </div>
    @else
        <div class="divide-y divide-slate-100">
            @foreach ($executions as $execution)
                @php $metrics = $metricsByExecution[$execution->id]; @endphp
                <article class="px-5 py-4 transition hover:bg-slate-50/70">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <a href="{{ route('executions.show', $execution) }}" wire:navigate class="text-base font-semibold text-slate-900 hover:text-primary-700">{{ $execution->symbol }}</a>
                                <x-direction-badge :direction="$execution->direction" />
                                <span class="rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ strtoupper($execution->market->value) }}</span>
                            </div>
                            <p class="mt-1 truncate text-sm text-slate-500">
                                {{ $execution->strategyVersion->strategy->name }} · v{{ $execution->strategyVersion->version_number }}
                            </p>
                        </div>
                        <div class="grid grid-cols-3 gap-3 text-right sm:min-w-[300px]">
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Open Qty</p>
                                <p class="font-mono text-sm font-semibold text-slate-900 tabular-nums">{{ $fmt($metrics->openQuantity) }}</p>
                            </div>
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Closed</p>
                                <p class="font-mono text-sm font-semibold text-slate-900 tabular-nums">{{ $fmt($metrics->closedQuantity) }}</p>
                            </div>
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Net P&L</p>
                                <p @class([
                                    'font-mono text-sm font-semibold tabular-nums',
                                    'text-emerald-600' => bccomp($metrics->netPnl, '0', 8) > 0,
                                    'text-rose-600' => bccomp($metrics->netPnl, '0', 8) < 0,
                                    'text-slate-900' => bccomp($metrics->netPnl, '0', 8) === 0,
                                ])>{{ bccomp($metrics->netPnl, '0', 8) > 0 ? '+' : '' }}{{ $fmt($metrics->netPnl) }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <a href="{{ route('executions.show', $execution) }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">
                            Manage
                            <i class="fas fa-arrow-right text-[10px]"></i>
                        </a>
                        <span class="text-xs text-slate-500">Opened {{ optional($execution->opened_at)->format('M j · H:i') }}</span>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</section>
