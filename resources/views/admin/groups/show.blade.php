@php
    use App\Domain\Execution\Support\ExecutionGroupMetrics;
    use App\Domain\Execution\Support\PnlCalculator;

    $allInGroup = $group->executions;
    $groupStatus = ExecutionGroupMetrics::derivedStatus($allInGroup);
    $groupPnl    = ExecutionGroupMetrics::aggregateRealizedPnl($allInGroup);
    $groupNetDir = ExecutionGroupMetrics::netDirection($allInGroup);
    
    $groupClosed = $groupStatus === 'closed';
    $gIsWin  = PnlCalculator::isWin($groupPnl);
    $gIsLoss = PnlCalculator::isLoss($groupPnl);
    $gTone   = $gIsWin ? 'long' : ($gIsLoss ? 'short' : 'default');
    $gSign   = $gIsWin ? '+' : '';

    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim($v, '0'), '.') ?: '0');
@endphp

<x-app-layout>
    <div class="space-y-6">
        {{-- Header --}}
        <div>
            <nav class="flex items-center gap-2 text-xs text-slate-500">
                <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                <span class="font-medium text-slate-700">Group #{{ $group->id }}</span>
            </nav>

            <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $group->label ?: 'Execution Group #'.$group->id }}</h1>
                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $groupStatus === 'closed' ? 'bg-slate-100 text-slate-700' : 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20' }}">
                            {{ strtoupper(str_replace('_', ' ', $groupStatus)) }}
                        </span>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <a href="{{ route('executions.index') }}" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 shadow-sm transition-all hover:bg-slate-50 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:ring-offset-2">
                        Back to Executions
                    </a>
                </div>
            </div>
        </div>

        @if (session('status'))
            <div class="rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-inset ring-emerald-600/20">
                {{ session('status') }}
            </div>
        @endif

        {{-- Top Row: Outcome & Details --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2 space-y-6">
                {{-- Group Outcome --}}
                <section class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
                    <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5zm-5 5a2 2 0 012.828 0 1 1 0 101.414-1.414 4 4 0 00-5.656 0l-3 3a4 4 0 105.656 5.656l1.5-1.5a1 1 0 10-1.414-1.414l-1.5 1.5a2 2 0 11-2.828-2.828l3-3z" clip-rule="evenodd"/></svg>
                        </span>
                        <h2 class="text-base font-semibold text-slate-900">Combined Outcome</h2>
                    </header>
                    <div class="grid grid-cols-1 gap-4 px-6 py-5 sm:grid-cols-3">
                        <x-stat-card label="Group P&L" :tone="$groupClosed ? $gTone : 'default'" :value="$groupClosed ? $gSign.$fmt($groupPnl) : '—'" :meta="$allInGroup->count().' positions'" />
                        <x-stat-card label="Net Direction" :value="$groupNetDir ? strtoupper($groupNetDir) : '—'" meta="Across the structure" />
                        <x-stat-card label="Winners" :value="ExecutionGroupMetrics::winnerCount($allInGroup).' of '.$allInGroup->count()" meta="Per-execution wins" />
                    </div>
                </section>
            </div>

            <div class="space-y-6">
                {{-- Group Details --}}
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm h-full">
                    <header class="border-b border-slate-100 px-6 py-4">
                        <h2 class="text-base font-semibold text-slate-900">Group Details</h2>
                    </header>
                    <div class="px-6 py-5">
                        <h3 class="mb-1 text-xs font-semibold uppercase tracking-wider text-slate-500">Group Notes</h3>
                        <p class="mb-5 whitespace-pre-wrap text-sm text-slate-700">{{ $group->notes ?: 'No notes.' }}</p>
                        
                        <h3 class="mb-1 text-xs font-semibold uppercase tracking-wider text-slate-500">Strategy Version</h3>
                        <p class="text-sm font-medium text-slate-900">
                            {{ $group->strategyVersion->strategy->name }} 
                            <span class="font-normal text-slate-500">(v{{ $group->strategyVersion->version_number }})</span>
                        </p>
                    </div>
                    <footer class="rounded-b-2xl bg-slate-50 px-6 py-3 text-xs font-medium text-slate-500 mt-auto">
                        Group formed: {{ $group->decided_at->format('M j, Y H:i') }}
                    </footer>
                </section>
            </div>
        </div>

        {{-- Full Width Bottom Row --}}
        <div class="space-y-6">
            {{-- Executions List --}}
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="border-b border-slate-100 px-6 py-4">
                    <h2 class="text-base font-semibold text-slate-900">Executions in this Group</h2>
                </header>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm text-slate-600">
                        <thead class="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-6 py-3 font-semibold">Planned</th>
                                <th class="px-6 py-3 font-semibold">Symbol</th>
                                <th class="px-6 py-3 font-semibold">Market</th>
                                <th class="px-6 py-3 font-semibold">Direction</th>
                                <th class="px-6 py-3 font-semibold text-right">P&L</th>
                                <th class="px-6 py-3 font-semibold">Status</th>
                                <th class="px-6 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($allInGroup as $e)
                                <tr class="transition-colors hover:bg-slate-50/50">
                                    <td class="px-6 py-4 font-mono text-slate-500">{{ $e->planned_at->format('Y-m-d H:i') }}</td>
                                    <td class="px-6 py-4 font-semibold text-slate-900">{{ $e->symbol }}</td>
                                    <td class="px-6 py-4 text-xs font-medium text-slate-500">{{ strtoupper($e->market->value) }}</td>
                                    <td class="px-6 py-4"><x-direction-badge :direction="$e->direction" /></td>
                                    <td class="px-6 py-4 text-right">
                                        @if ($e->realized_pnl !== null)
                                            @php
                                                $isWin  = PnlCalculator::isWin((string) $e->realized_pnl);
                                                $isLoss = PnlCalculator::isLoss((string) $e->realized_pnl);
                                                $cls    = $isWin ? 'text-emerald-600' : ($isLoss ? 'text-rose-600' : 'text-slate-600');
                                                $sign   = $isWin ? '+' : '';
                                            @endphp
                                            <span class="font-mono font-medium {{ $cls }}">{{ $sign.$fmt((string) $e->realized_pnl) }}</span>
                                        @else
                                            <span class="text-slate-400">—</span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4"><x-execution-status-badge :status="$e->status" /></td>
                                    <td class="px-6 py-4 text-right">
                                        <a href="{{ route('executions.show', $e) }}" class="text-primary-600 hover:text-primary-700 font-medium">View</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Close All Open Legs Form --}}
            @livewire('executions.close-group-form', ['group' => $group])

            {{-- Group-level journal --}}
            <div class="lg:w-2/3">
                @livewire('journal.journal-entry-form', ['group' => $group])
            </div>
        </div>
    </div>
</x-app-layout>
