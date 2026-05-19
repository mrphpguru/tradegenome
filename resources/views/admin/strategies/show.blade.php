@php
    use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
    use App\Domain\Execution\Support\PnlCalculator;

    $strategy->load('versions');
    $active = $strategy->versions->firstWhere('is_active', true);

    $executionRepo = app(StrategyExecutionRepository::class);
    $stats         = $executionRepo->aggregatesForStrategy($strategy->id);
    $recentTrades  = $executionRepo->recentForStrategy($strategy->id, 10);

    $resolvedClosed = max(0, $stats['winners'] + $stats['losers']);
    $winRate        = $resolvedClosed > 0 ? round(($stats['winners'] / $resolvedClosed) * 100, 1) : null;

    $isPnlWin  = PnlCalculator::isWin($stats['total_pnl']);
    $isPnlLoss = PnlCalculator::isLoss($stats['total_pnl']);
    $pnlTone   = $isPnlWin ? 'long' : ($isPnlLoss ? 'short' : 'default');
    $pnlSign   = $isPnlWin ? '+' : '';

    $fmt = static fn (string $v): string => rtrim(rtrim($v, '0'), '.') ?: '0';
@endphp

<x-app-layout>
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <nav class="flex items-center gap-2 text-xs text-slate-500">
                <a href="{{ route('strategies.index') }}" wire:navigate class="hover:text-slate-700">Strategies</a>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                <span class="font-medium text-slate-700">{{ $strategy->name }}</span>
            </nav>

            <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $strategy->name }}</h1>
                        @if ($active)
                            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-100">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                v{{ $active->version_number }}
                            </span>
                            @if ($active->timeframe)
                                <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-600">{{ $active->timeframe }}</span>
                            @endif
                        @else
                            <span class="inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 ring-1 ring-amber-100">no active version</span>
                        @endif
                    </div>
                    @if ($strategy->description)
                        <p class="max-w-2xl text-sm text-slate-500">{{ $strategy->description }}</p>
                    @endif
                </div>
                <a href="{{ route('strategies.index') }}" wire:navigate class="inline-flex items-center gap-2 self-start rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd"/></svg>
                    Back to strategies
                </a>
            </div>
        </div>

        @if (session('status'))
            <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        {{-- KPI strip --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-stat-card
                label="Open Positions"
                :value="number_format($stats['open'])"
                :meta="$stats['planned'] > 0 ? $stats['planned'].' planned' : 'No open trades'"
                tone="accent" />
            <x-stat-card
                label="Realized P&L"
                :tone="$pnlTone"
                :value="$pnlSign.$fmt($stats['total_pnl'])"
                :meta="$stats['closed'].' closed trades'" />
            <x-stat-card
                label="Win Rate"
                :value="$winRate !== null ? $winRate.'%' : '—'"
                :meta="$resolvedClosed > 0 ? $stats['winners'].' of '.$resolvedClosed.' resolved' : 'Awaiting closes'" />
            <x-stat-card
                label="Avg Win / Loss"
                :value="$fmt($stats['avg_win']).' / '.$fmt($stats['avg_loss'])"
                :meta="'Best '.$fmt($stats['best_pnl']).' · Worst '.$fmt($stats['worst_pnl'])" />
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            {{-- Left column: quick log + recent trades --}}
            <div class="space-y-6 lg:col-span-2">
                @livewire('strategies.quick-trade-form', ['strategy' => $strategy])

                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z"/></svg>
                            </span>
                            <h3 class="text-base font-semibold text-slate-900">Recent trades</h3>
                        </div>
                        @if ($recentTrades->isNotEmpty())
                            <a href="{{ route('executions.index') }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                                View all
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                            </a>
                        @endif
                    </header>

                    @if ($recentTrades->isEmpty())
                        <x-empty-state
                            title="No trades in this strategy yet"
                            description="Use the Log Trade button above to record your first trade under this strategy."
                        >
                            <x-slot name="icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
                                    <path d="M13 4.5 5 13.5h6.5L11 19.5l8-9h-6.5l.5-6Z"/>
                                </svg>
                            </x-slot>
                        </x-empty-state>
                    @else
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                                    <tr>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">When</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Symbol</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Direction</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Qty</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Entry</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">P&amp;L</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Status</th>
                                        <th class="px-5 py-3 text-right font-semibold"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($recentTrades as $t)
                                        @php
                                            $w    = $t->realized_pnl !== null && PnlCalculator::isWin((string) $t->realized_pnl);
                                            $l    = $t->realized_pnl !== null && PnlCalculator::isLoss((string) $t->realized_pnl);
                                            $cls  = $w ? 'text-emerald-600' : ($l ? 'text-rose-600' : 'text-slate-600');
                                            $sign = $w ? '+' : '';
                                        @endphp
                                        <tr class="transition hover:bg-slate-50/60">
                                            <td class="whitespace-nowrap px-5 py-3.5 text-slate-500 tabular-nums">{{ $t->planned_at->format('M j · H:i') }}</td>
                                            <td class="px-5 py-3.5"><span class="font-semibold text-slate-900">{{ $t->symbol }}</span></td>
                                            <td class="px-5 py-3.5"><x-direction-badge :direction="$t->direction" /></td>
                                            <td class="px-5 py-3.5 text-right font-mono tabular-nums text-slate-700"><x-num :value="$t->planned_quantity" /></td>
                                            <td class="px-5 py-3.5 text-right font-mono tabular-nums text-slate-700"><x-num :value="$t->planned_entry" /></td>
                                            <td class="whitespace-nowrap px-5 py-3.5 text-right font-mono tabular-nums">
                                                @if ($t->realized_pnl !== null)
                                                    <span class="font-semibold {{ $cls }}">{{ $sign.$fmt((string) $t->realized_pnl) }}</span>
                                                @else
                                                    <span class="text-slate-300">—</span>
                                                @endif
                                            </td>
                                            <td class="px-5 py-3.5"><x-execution-status-badge :status="$t->status" /></td>
                                            <td class="px-5 py-3.5 text-right">
                                                <a href="{{ route('executions.show', $t) }}" wire:navigate class="inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                                                    Open
                                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>

                {{-- AN-2 Strategy Pages insight surface — narrative evolution cards.
                     Renders nothing for single-version strategies. --}}
                @livewire('insights.strategy-evolution-panel', ['strategy' => $strategy], key('strategy-evolution-'.$strategy->id))
            </div>

            {{-- Right rail --}}
            <aside class="space-y-6">
                {{-- Active rules --}}
                @if ($active)
                    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                            <h3 class="text-sm font-semibold text-slate-900">Strategy rules</h3>
                            <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">v{{ $active->version_number }}</span>
                        </header>
                        <div class="space-y-4 px-5 py-5 text-sm">
                            @if ($active->entry_rules)
                                <div>
                                    <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-emerald-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                        Entry
                                    </p>
                                    <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $active->entry_rules }}</p>
                                </div>
                            @endif
                            @if ($active->exit_rules)
                                <div>
                                    <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-rose-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>
                                        Exit
                                    </p>
                                    <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $active->exit_rules }}</p>
                                </div>
                            @endif
                            @if ($active->risk_rules)
                                <div>
                                    <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-amber-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                                        Risk
                                    </p>
                                    <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $active->risk_rules }}</p>
                                </div>
                            @endif
                            @if (! $active->entry_rules && ! $active->exit_rules && ! $active->risk_rules)
                                <p class="text-slate-500">No rules documented yet for this version.</p>
                            @endif
                        </div>
                    </section>
                @endif

                {{-- Versions --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 class="text-sm font-semibold text-slate-900">Versions</h3>
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600 tabular-nums">{{ $strategy->versions->count() }}</span>
                    </header>
                    <ol class="divide-y divide-slate-100">
                        @foreach ($strategy->versions->sortByDesc('version_number') as $version)
                            <li class="px-5 py-4">
                                <div class="flex items-center gap-2">
                                    <span class="font-semibold text-slate-900">v{{ $version->version_number }}</span>
                                    @if ($version->is_active)
                                        <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">
                                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                            ACTIVE
                                        </span>
                                    @endif
                                    <span class="ml-auto font-mono text-xs text-slate-400 tabular-nums">{{ optional($version->effective_from)->format('M j, Y') }}</span>
                                </div>
                                @if ($version->notes)
                                    <p class="mt-2 text-sm text-slate-600">{{ \Illuminate\Support\Str::limit($version->notes, 110) }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </section>

                @livewire('strategies.publish-version-form', ['strategy' => $strategy])
            </aside>
        </div>
    </div>
</x-app-layout>
