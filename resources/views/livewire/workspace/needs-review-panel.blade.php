<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Needs Review</h2>
            <p class="text-xs text-slate-500">Closed trades waiting for reflection</p>
        </div>
    </header>

    @if ($executions->isEmpty())
        <div class="px-5 py-8 text-center">
            <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-50 text-emerald-500">
                <i class="fas fa-check"></i>
            </div>
            <p class="mt-3 text-sm font-semibold text-slate-800">Review queue clear</p>
            <p class="mt-1 text-sm text-slate-500">Closed executions with missing reflection will appear here.</p>
        </div>
    @else
        <div class="divide-y divide-slate-100">
            @foreach ($executions as $execution)
                <article class="px-5 py-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <a href="{{ route('executions.show', $execution) }}" wire:navigate class="font-semibold text-slate-900 hover:text-primary-700">{{ $execution->symbol }}</a>
                            <p class="mt-1 truncate text-xs text-slate-500">{{ $execution->strategyVersion->strategy->name }} · closed {{ optional($execution->closed_at)->format('M j · H:i') }}</p>
                        </div>
                        @if ($execution->realized_pnl !== null)
                            <span @class([
                                'font-mono text-xs font-semibold tabular-nums',
                                'text-emerald-600' => bccomp((string) $execution->realized_pnl, '0', 8) > 0,
                                'text-rose-600' => bccomp((string) $execution->realized_pnl, '0', 8) < 0,
                                'text-slate-500' => bccomp((string) $execution->realized_pnl, '0', 8) === 0,
                            ])>{{ bccomp((string) $execution->realized_pnl, '0', 8) > 0 ? '+' : '' }}{{ rtrim(rtrim((string) $execution->realized_pnl, '0'), '.') }}</span>
                        @endif
                    </div>
                    <a href="{{ route('executions.show', $execution) }}" wire:navigate class="mt-3 inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                        Review
                        <i class="fas fa-pen text-[10px] text-slate-400"></i>
                    </a>
                </article>
            @endforeach
        </div>
    @endif
</section>
