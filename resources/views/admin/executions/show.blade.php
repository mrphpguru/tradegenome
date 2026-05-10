@php
    use App\Domain\Execution\Enums\ExecutionStatus;
    use App\Domain\Execution\Support\ExecutionGroupMetrics;
    use App\Domain\Execution\Support\PnlCalculator;

    $execution->load(['legs', 'strategyVersion.strategy', 'journalEntry', 'executionGroup.executions']);

    $isPlanned   = $execution->status === ExecutionStatus::Planned;
    $isOpen      = $execution->status === ExecutionStatus::Open;
    $isClosed    = $execution->status === ExecutionStatus::Closed;
    $isCancelled = $execution->status === ExecutionStatus::Cancelled;
    $isAbandoned = $execution->status === ExecutionStatus::Abandoned;

    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim($v, '0'), '.') ?: '0');

    $pnlIsWin = $pnlIsLoss = false;
    $pnlTone  = 'default';
    $pnlSign  = '';
    $holdMin  = null;
    if ($isClosed && $execution->realized_pnl !== null) {
        $pnlIsWin   = PnlCalculator::isWin((string) $execution->realized_pnl);
        $pnlIsLoss  = PnlCalculator::isLoss((string) $execution->realized_pnl);
        $pnlTone    = $pnlIsWin ? 'long' : ($pnlIsLoss ? 'short' : 'default');
        $pnlSign    = $pnlIsWin ? '+' : '';
        $holdMin    = ($execution->opened_at && $execution->closed_at)
            ? $execution->opened_at->diffInMinutes($execution->closed_at)
            : null;
    }

    $group       = $execution->executionGroup;
    $allInGroup  = $group?->executions ?? collect();

    $groupClosed = false;
    $groupStatus = null;
    $groupPnl    = '0';
    $groupNetDir = null;
    $gTone       = 'default';
    $gSign       = '';
    if ($group) {
        $groupStatus = ExecutionGroupMetrics::derivedStatus($allInGroup);
        $groupPnl    = ExecutionGroupMetrics::aggregateRealizedPnl($allInGroup);
        $groupNetDir = ExecutionGroupMetrics::netDirection($allInGroup);
        $groupClosed = $groupStatus === 'closed';
        if ($groupClosed) {
            $gIsWin  = PnlCalculator::isWin($groupPnl);
            $gIsLoss = PnlCalculator::isLoss($groupPnl);
            $gTone   = $gIsWin ? 'long' : ($gIsLoss ? 'short' : 'default');
            $gSign   = $gIsWin ? '+' : '';
        }
    }

    $isPaper = $execution->execution_environment->value === 'paper';
@endphp

<x-app-layout>
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <nav class="flex items-center gap-2 text-xs text-slate-500">
                <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                <span class="font-medium text-slate-700">#{{ $execution->id }}</span>
            </nav>

            <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $execution->symbol }}</h1>
                        <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ strtoupper($execution->market->value) }}</span>
                        <x-direction-badge :direction="$execution->direction" />
                        <x-execution-status-badge :status="$execution->status" />
                        <span @class([
                            'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1',
                            'bg-amber-50 text-amber-700 ring-amber-100' => $isPaper,
                            'bg-emerald-50 text-emerald-700 ring-emerald-100' => ! $isPaper,
                        ])>
                            <span @class([
                                'h-1.5 w-1.5 rounded-full',
                                'bg-amber-500' => $isPaper,
                                'bg-emerald-500' => ! $isPaper,
                            ])></span>
                            {{ strtoupper($execution->execution_environment->value) }}
                        </span>
                        @if ($group)
                            <a href="#group" class="inline-flex items-center gap-1 rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700 ring-1 ring-primary-100 hover:bg-primary-100">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5z" clip-rule="evenodd"/></svg>
                                Group #{{ $group->id }}
                            </a>
                        @endif
                    </div>
                    <p class="text-sm text-slate-500">
                        <a href="{{ route('strategies.show', $execution->strategyVersion->strategy) }}" wire:navigate class="font-medium text-slate-700 hover:text-primary-700">
                            {{ $execution->strategyVersion->strategy->name }}
                        </a>
                        · v{{ $execution->strategyVersion->version_number }}
                        @if ($execution->strategyVersion->timeframe) · {{ $execution->strategyVersion->timeframe }} @endif
                    </p>
                </div>

                <a href="{{ route('executions.index') }}" wire:navigate class="inline-flex items-center gap-2 self-start rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd"/></svg>
                    Back to executions
                </a>
            </div>
        </div>

        @if (session('status'))
            <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            {{-- Main column --}}
            <div class="space-y-6 lg:col-span-2">
                {{-- Plan Summary --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                        <div class="flex items-center gap-2">
                            <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M4 4a2 2 0 012-2h8a2 2 0 012 2v12a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm3 1h6v2H7V5zm0 4h6v2H7V9zm0 4h4v2H7v-2z" clip-rule="evenodd"/></svg>
                            </span>
                            <div>
                                <h2 class="text-base font-semibold text-slate-900">Plan summary</h2>
                                <p class="text-xs text-slate-500">Captured intent at planning time</p>
                            </div>
                        </div>
                    </header>
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-4 px-6 py-5 sm:grid-cols-4">
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Quantity</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-slate-900"><x-num :value="$execution->planned_quantity" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Entry</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-slate-900"><x-num :value="$execution->planned_entry" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Stop</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-rose-600"><x-num :value="$execution->planned_stop" /></dd>
                        </div>
                        <div>
                            <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Target</dt>
                            <dd class="mt-1 font-mono text-sm tabular-nums text-emerald-600"><x-num :value="$execution->planned_target" /></dd>
                        </div>

                        @if ($execution->session_type)
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Session</dt>
                                <dd class="mt-1 text-sm text-slate-900">{{ $execution->session_type->label() }}</dd>
                            </div>
                        @endif
                        @if ($execution->market_regime)
                            <div>
                                <dt class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Regime</dt>
                                <dd class="mt-1 text-sm text-slate-900">{{ $execution->market_regime->label() }}</dd>
                            </div>
                        @endif
                    </dl>

                    <div class="grid grid-cols-1 gap-x-6 gap-y-3 border-t border-slate-100 bg-slate-50/50 px-6 py-4 text-xs text-slate-500 sm:grid-cols-3">
                        <div class="flex items-center gap-1.5">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 text-slate-400"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9 9V5a1 1 0 112 0v3.586l1.707 1.707a1 1 0 01-1.414 1.414L9 9z" clip-rule="evenodd"/></svg>
                            Planned <span class="font-mono tabular-nums text-slate-700">{{ $execution->planned_at->format('M j, Y · H:i') }}</span>
                        </div>
                        @if ($execution->opened_at)
                            <div class="flex items-center gap-1.5">
                                <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                                Opened <span class="font-mono tabular-nums text-slate-700">{{ $execution->opened_at->format('M j, Y · H:i') }}</span>
                            </div>
                        @endif
                        @if ($execution->closed_at)
                            <div class="flex items-center gap-1.5">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                Closed <span class="font-mono tabular-nums text-slate-700">{{ $execution->closed_at->format('M j, Y · H:i') }}</span>
                            </div>
                        @endif
                    </div>
                </section>

                {{-- Lifecycle action --}}
                @if ($isPlanned)
                    @livewire('executions.open-execution-form', ['execution' => $execution])
                @elseif ($isOpen)
                    @livewire('executions.close-execution-form', ['execution' => $execution])
                @elseif ($isClosed)
                    <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                            <div class="flex items-center gap-2">
                                <span class="flex h-7 w-7 items-center justify-center rounded-lg {{ $pnlIsWin ? 'bg-emerald-50 text-emerald-600 ring-emerald-100' : ($pnlIsLoss ? 'bg-rose-50 text-rose-600 ring-rose-100' : 'bg-slate-50 text-slate-500 ring-slate-100') }} ring-1">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm.707-10.293a1 1 0 00-1.414 0L6.586 10.414a1 1 0 001.414 1.414L10 9.828l1.293 1.293a1 1 0 001.414 0l3.293-3.293a1 1 0 00-1.414-1.414L13 9 10.707 7.707z" clip-rule="evenodd"/></svg>
                                </span>
                                <div>
                                    <h2 class="text-base font-semibold text-slate-900">Realized P&amp;L</h2>
                                    <p class="text-xs text-slate-500">{{ $pnlIsWin ? 'Winner' : ($pnlIsLoss ? 'Loser' : 'Breakeven') }}</p>
                                </div>
                            </div>
                            @if ($holdMin !== null)
                                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">
                                    Held {{ $holdMin }} min
                                </span>
                            @endif
                        </header>

                        <div class="grid grid-cols-1 gap-4 px-6 py-5 sm:grid-cols-3">
                            <x-stat-card label="P&L" :tone="$pnlTone"
                                :value="$pnlSign.$fmt((string) $execution->realized_pnl)"
                                :meta="$pnlIsWin ? 'Winner' : ($pnlIsLoss ? 'Loser' : 'Breakeven')" />
                            <x-stat-card label="R-Multiple"
                                :value="$execution->realized_r !== null ? $execution->realized_r.'R' : '—'"
                                :meta="$execution->realized_r !== null ? 'Realized vs planned risk' : 'No stop set'" />
                            <x-stat-card label="Legs" :value="(string) $execution->legs->count()" meta="Entry / scale-in / exit" />
                        </div>
                    </section>
                @elseif ($isCancelled)
                    <div class="flex items-center justify-center gap-3 rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-sm text-slate-500">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5 text-slate-400"><path fill-rule="evenodd" d="M13.477 14.89A6 6 0 015.11 6.524l8.367 8.368zm1.414-1.414L6.524 5.11a6 6 0 018.367 8.367zM18 10a8 8 0 11-16 0 8 8 0 0116 0z" clip-rule="evenodd"/></svg>
                        Execution cancelled — never entered the market.
                    </div>
                @elseif ($isAbandoned)
                    <div class="flex items-center justify-center gap-3 rounded-2xl border border-dashed border-amber-300 bg-amber-50 px-6 py-10 text-sm text-amber-800">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5 text-amber-500"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
                        Execution abandoned mid-trade. No realized P&amp;L recorded.
                    </div>
                @endif

                {{-- Add linked --}}
                @if ($isPlanned || $isOpen)
                    @livewire('executions.add-linked-execution-form', ['execution' => $execution])
                @endif

                {{-- Group outcome --}}
                @if ($group)
                    <section id="group" class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
                        <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                            <div class="flex items-center gap-2">
                                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5zm-5 5a2 2 0 012.828 0 1 1 0 101.414-1.414 4 4 0 00-5.656 0l-3 3a4 4 0 105.656 5.656l1.5-1.5a1 1 0 10-1.414-1.414l-1.5 1.5a2 2 0 11-2.828-2.828l3-3z" clip-rule="evenodd"/></svg>
                                </span>
                                <div>
                                    <h2 class="text-base font-semibold text-slate-900">Group outcome</h2>
                                    <p class="text-xs text-slate-500">{{ $group->label ?: 'Group #'.$group->id }}</p>
                                </div>
                            </div>
                            <a href="{{ route('groups.show', $group) }}" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2">
                                View Group Dashboard
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                            </a>
                        </header>
                        <div class="grid grid-cols-1 gap-4 px-6 py-5 sm:grid-cols-3">
                            <x-stat-card label="Group P&L" :tone="$groupClosed ? $gTone : 'default'" :value="$groupClosed ? $gSign.$fmt($groupPnl) : '—'" :meta="$allInGroup->count().' positions'" />
                            <x-stat-card label="Net Direction" :value="$groupNetDir ? strtoupper($groupNetDir) : '—'" meta="Across the structure" />
                            <x-stat-card label="Winners" :value="ExecutionGroupMetrics::winnerCount($allInGroup).' of '.$allInGroup->count()" meta="Per-execution wins" />
                        </div>
                    </section>
                @endif

                {{-- Journal --}}
                @livewire('journal.journal-entry-form', ['execution' => $execution])

                {{-- Legs --}}
                @if ($execution->legs->isNotEmpty())
                    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                        <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                            <div class="flex items-center gap-2">
                                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm0 4a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z"/></svg>
                                </span>
                                <h2 class="text-base font-semibold text-slate-900">Legs</h2>
                            </div>
                            <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600 tabular-nums">{{ $execution->legs->count() }}</span>
                        </header>
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                                    <tr>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Time</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Kind</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-left font-semibold">Side</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Quantity</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Price</th>
                                        <th class="whitespace-nowrap px-5 py-3 text-right font-semibold">Fees</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($execution->legs as $leg)
                                        <tr class="transition hover:bg-slate-50/60">
                                            <td class="whitespace-nowrap px-5 py-3 font-mono text-xs tabular-nums text-slate-500">{{ $leg->executed_at->format('M j · H:i') }}</td>
                                            <td class="px-5 py-3 text-xs font-medium uppercase tracking-wider text-slate-600">{{ str_replace('_', ' ', $leg->kind->value) }}</td>
                                            <td class="px-5 py-3"><x-side-badge :side="$leg->side" /></td>
                                            <td class="px-5 py-3 text-right font-mono tabular-nums text-slate-900"><x-num :value="$leg->quantity" /></td>
                                            <td class="px-5 py-3 text-right font-mono tabular-nums text-slate-900"><x-num :value="$leg->price" /></td>
                                            <td class="px-5 py-3 text-right font-mono tabular-nums text-slate-500"><x-num :value="$leg->fees" /></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif
            </div>

            {{-- Right rail --}}
            <aside class="space-y-4">
                {{-- Strategy info --}}
                <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-primary-600">
                        <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                        Strategy
                    </div>
                    <h3 class="mt-2 text-base font-semibold text-slate-900">{{ $execution->strategyVersion->strategy->name }}</h3>
                    <p class="mt-1 text-sm text-slate-500">
                        Running version <span class="font-semibold text-slate-700">{{ $execution->strategyVersion->version_number }}</span>
                        @if ($execution->strategyVersion->timeframe) · {{ $execution->strategyVersion->timeframe }} @endif
                    </p>
                    <a href="{{ route('strategies.show', $execution->strategyVersion->strategy) }}" wire:navigate class="mt-4 inline-flex items-center gap-1 text-sm font-semibold text-primary-600 hover:text-primary-700">
                        View strategy
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                    </a>
                </section>

                {{-- Linked positions --}}
                @if ($group)
                    <section class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
                        <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                            <div class="flex items-center gap-2">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-primary-500"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5z" clip-rule="evenodd"/></svg>
                                <h3 class="text-sm font-semibold text-slate-900">Linked positions</h3>
                            </div>
                            <span class="text-xs font-semibold text-slate-500">{{ $allInGroup->count() }} total</span>
                        </header>
                        <ul class="divide-y divide-slate-100">
                            @foreach ($allInGroup as $sibling)
                                <li class="flex items-center gap-2 px-5 py-3">
                                    @if ($sibling->id === $execution->id)
                                        <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                                        <span class="font-semibold text-slate-900">{{ $sibling->symbol }}</span>
                                        <span class="ml-auto rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700">this</span>
                                    @else
                                        <a href="{{ route('executions.show', $sibling) }}" wire:navigate class="font-semibold text-slate-700 hover:text-primary-700">{{ $sibling->symbol }}</a>
                                        <x-direction-badge :direction="$sibling->direction" />
                                        @if ($sibling->realized_pnl !== null)
                                            @php
                                                $sIsWin = PnlCalculator::isWin((string) $sibling->realized_pnl);
                                                $sIsLoss = PnlCalculator::isLoss((string) $sibling->realized_pnl);
                                                $sCls = $sIsWin ? 'text-emerald-600' : ($sIsLoss ? 'text-rose-600' : 'text-slate-600');
                                                $sSign = $sIsWin ? '+' : '';
                                            @endphp
                                            <span class="ml-auto font-mono text-xs font-semibold tabular-nums {{ $sCls }}">{{ $sSign.$fmt((string) $sibling->realized_pnl) }}</span>
                                        @else
                                            <span class="ml-auto"><x-execution-status-badge :status="$sibling->status" /></span>
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($group->notes)
                            <div class="border-t border-slate-100 px-5 py-4">
                                <p class="text-xs font-semibold uppercase tracking-wider text-slate-500">Group notes</p>
                                <p class="mt-1.5 whitespace-pre-wrap text-sm text-slate-600">{{ $group->notes }}</p>
                            </div>
                        @endif
                        <div class="border-t border-slate-100 bg-slate-50/50 px-5 py-3 text-xs text-slate-500">
                            Decided <span class="font-mono tabular-nums">{{ $group->decided_at->format('M j, Y · H:i') }}</span>
                        </div>
                    </section>
                @endif
            </aside>
        </div>
    </div>
</x-app-layout>
