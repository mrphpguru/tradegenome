@php
    $fmt = static fn (?string $v): string => $v === null ? '-' : (rtrim(rtrim($v, '0'), '.') ?: '0');
@endphp

<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Planned Executions</h2>
            <p class="text-xs text-slate-500">Setups waiting for the trigger</p>
        </div>
        <a href="{{ route('executions.create') }}" wire:navigate class="text-sm font-semibold text-primary-600 hover:text-primary-700">Plan new</a>
    </header>

    @if ($executions->isEmpty())
        <div class="px-5 py-8 text-center">
            <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-400">
                <i class="fas fa-clipboard-list"></i>
            </div>
            <p class="mt-3 text-sm font-semibold text-slate-800">No planned executions</p>
            <p class="mt-1 text-sm text-slate-500">Capture the plan before the market asks you to improvise.</p>
        </div>
    @else
        <div class="divide-y divide-slate-100">
            @foreach ($executions as $execution)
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
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Qty</p>
                                <p class="font-mono text-sm font-semibold text-slate-900 tabular-nums">{{ $fmt($execution->planned_quantity) }}</p>
                            </div>
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Entry</p>
                                <p class="font-mono text-sm font-semibold text-slate-900 tabular-nums">{{ $fmt($execution->planned_entry) }}</p>
                            </div>
                            <div>
                                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Stop</p>
                                <p class="font-mono text-sm font-semibold text-rose-600 tabular-nums">{{ $fmt($execution->planned_stop) }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <a href="{{ route('executions.show', $execution) }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700">
                            Start
                            <i class="fas fa-play text-[10px]"></i>
                        </a>
                        <span class="text-xs text-slate-500">Planned {{ $execution->planned_at->format('M j · H:i') }}</span>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</section>
