@php
    use App\Domain\Execution\Support\PnlCalculator;

    $fmt = static fn (string $v): string => rtrim(rtrim($v, '0'), '.') ?: '0';

    $pnlCmp    = bccomp($periodPnl, '0', 2);
    $pnlIsWin  = $pnlCmp > 0;
    $pnlIsLoss = $pnlCmp < 0;
    $pnlTone   = $pnlIsWin ? 'long' : ($pnlIsLoss ? 'short' : 'default');
    $pnlSign   = $pnlIsWin ? '+' : '';

    $minSample   = 3;
    $hasSample   = $health->sampleSize >= $minSample;

    $winRatePct  = $hasSample && $health->winRate->hasSamples()
        ? $fmt(bcmul($health->winRate->value, '100', 1)) . '%'
        : '—';

    $expectancy  = $hasSample && $health->expectancy->hasSamples()
        ? $pnlSign . $fmt($health->expectancy->value)
        : '—';

    $avgR        = $hasSample && $health->averageR->hasSamples()
        ? $fmt($health->averageR->value) . 'R'
        : '—';

    $periodLabels = [
        'today'   => 'Today',
        'week'    => 'This Week',
        'month'   => 'This Month',
        'quarter' => 'This Quarter',
        'year'    => 'This Year',
    ];

    $activeSignals = collect($signalReport->rows)
        ->filter(fn ($row) => $row->cohort->matching->sampleSize > 0)
        ->values();
@endphp

<div class="space-y-6">

    {{-- Period selector --}}
    <div class="flex items-center justify-between gap-4">
        <nav class="flex gap-1 rounded-xl bg-slate-100 p-1" aria-label="Time period">
            @foreach ($periodLabels as $key => $label)
                <button
                    wire:click="selectPeriod('{{ $key }}')"
                    @class([
                        'rounded-lg px-3 py-1.5 text-xs font-semibold transition',
                        'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200' => $selectedPeriod === $key,
                        'text-slate-500 hover:text-slate-700'                      => $selectedPeriod !== $key,
                    ])
                >{{ $label }}</button>
            @endforeach
        </nav>
        <span class="text-xs text-slate-400">{{ $period->label }}</span>
    </div>

    {{-- Health metrics strip --}}
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 xl:grid-cols-5">
        <x-stat-card
            label="Realized P&L"
            :value="$hasSample ? ($pnlSign . $fmt($periodPnl)) : '—'"
            :meta="$health->sampleSize . ' closed'"
            :tone="$hasSample ? $pnlTone : 'default'" />

        <x-stat-card
            label="Expectancy"
            :value="$expectancy"
            :meta="$hasSample ? 'avg per trade' : 'need ' . $minSample . '+ closes'"
            tone="default" />

        <x-stat-card
            label="Win Rate"
            :value="$winRatePct"
            :meta="$hasSample && $health->winRate->hasSamples() ? $health->winRate->sampleSize . ' resolved' : '—'"
            tone="default" />

        <x-stat-card
            label="Avg R"
            :value="$avgR"
            :meta="$hasSample ? $period->label : '—'"
            tone="default" />

        <x-stat-card
            label="Executions"
            :value="(string) $health->sampleSize"
            :meta="$operationalState->openCount . ' open · ' . $operationalState->plannedCount . ' planned'"
            tone="accent" />
    </div>

    {{-- Active Operational State --}}
    @if ($operationalState->openCount > 0 || $operationalState->plannedCount > 0 || $operationalState->needsReviewCount > 0)
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="flex items-center gap-2 border-b border-slate-100 px-6 py-4">
                <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-amber-50 text-amber-600 ring-1 ring-amber-100">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clip-rule="evenodd"/></svg>
                </span>
                <h3 class="text-sm font-semibold text-slate-900">Active Now</h3>
                <span class="text-xs text-slate-400">Live state — not filtered by period</span>
            </header>
            <div class="flex flex-wrap gap-6 px-6 py-5 text-sm">
                @if ($operationalState->openCount > 0)
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-slate-400">Open</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900">{{ $operationalState->openCount }}</p>
                    </div>
                @endif
                @if ($operationalState->plannedCount > 0)
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-slate-400">Planned</p>
                        <p class="mt-1 text-2xl font-semibold text-slate-900">{{ $operationalState->plannedCount }}</p>
                    </div>
                @endif
                @if ($operationalState->needsReviewCount > 0)
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-amber-600">Needs Review</p>
                        <p class="mt-1 text-2xl font-semibold text-amber-700">{{ $operationalState->needsReviewCount }}</p>
                        <a href="{{ route('executions.index') }}" wire:navigate class="mt-1 text-xs text-amber-600 hover:underline">Go to review queue</a>
                    </div>
                @endif
                @if ($operationalState->oldestOpenAt)
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-slate-400">Oldest Open</p>
                        <p class="mt-1 text-sm font-semibold text-slate-700">{{ \Carbon\Carbon::parse($operationalState->oldestOpenAt)->diffForHumans() }}</p>
                        <p class="text-xs text-slate-400">{{ \Carbon\Carbon::parse($operationalState->oldestOpenAt)->format('M j · H:i') }}</p>
                    </div>
                @endif
            </div>
        </section>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- Left column --}}
        <div class="space-y-6 lg:col-span-2">

            @livewire('strategies.quick-trade-form', ['strategy' => $strategy])

            {{-- Recent trades table --}}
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
                                                <span class="font-semibold {{ $cls }}">{{ $sign . $fmt((string) $t->realized_pnl) }}</span>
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

            {{-- Behavioral overlay (collapsed by default) --}}
            <div x-data="{ open: false }">
                <button
                    @click="open = !open"
                    class="flex w-full items-center justify-between rounded-2xl border border-slate-200 bg-white px-6 py-4 shadow-sm transition hover:border-slate-300"
                >
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-violet-50 text-violet-600 ring-1 ring-violet-100">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 6a3 3 0 11-6 0 3 3 0 016 0zM17 6a3 3 0 11-6 0 3 3 0 016 0zM12.93 17c.046-.327.07-.66.07-1a6.97 6.97 0 00-1.5-4.33A5 5 0 0119 16v1h-6.07zM6 11a5 5 0 015 5v1H1v-1a5 5 0 015-5z"/></svg>
                        </span>
                        <div class="text-left">
                            <p class="text-sm font-semibold text-slate-900">Behavioral signals this period</p>
                            <p class="text-xs text-slate-500">
                                @if ($activeSignals->isEmpty())
                                    No signals detected in {{ $period->label }}
                                @else
                                    {{ $activeSignals->count() }} signal {{ Str::plural('type', $activeSignals->count()) }} detected
                                @endif
                            </p>
                        </div>
                    </div>
                    <svg x-bind:class="open ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 shrink-0 text-slate-400 transition-transform">
                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd"/>
                    </svg>
                </button>

                <div x-show="open" x-collapse class="mt-1 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    @if ($activeSignals->isEmpty())
                        <p class="px-6 py-5 text-sm text-slate-500">No behavioral signals were detected in {{ $period->label }}.</p>
                    @else
                        <ul class="divide-y divide-slate-100">
                            @foreach ($activeSignals as $row)
                                <li class="flex items-center justify-between px-6 py-4">
                                    <span class="text-sm font-medium text-slate-700">{{ $row->label }}</span>
                                    <span class="rounded-full bg-violet-50 px-2.5 py-0.5 text-xs font-semibold text-violet-700 ring-1 ring-violet-100">
                                        {{ $row->cohort->matching->sampleSize }}×
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

        </div>

        {{-- Right column sidebar --}}
        <aside class="space-y-6">

            {{-- Active rules --}}
            @if ($activeVersion)
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
                        <h3 class="text-sm font-semibold text-slate-900">Strategy rules</h3>
                        <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-100">v{{ $activeVersion->version_number }}</span>
                    </header>
                    <div class="space-y-4 px-5 py-5 text-sm">
                        @if ($activeVersion->entry_rules)
                            <div>
                                <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-emerald-700">
                                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                    Entry
                                </p>
                                <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $activeVersion->entry_rules }}</p>
                            </div>
                        @endif
                        @if ($activeVersion->exit_rules)
                            <div>
                                <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-rose-700">
                                    <span class="h-1.5 w-1.5 rounded-full bg-rose-500"></span>
                                    Exit
                                </p>
                                <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $activeVersion->exit_rules }}</p>
                            </div>
                        @endif
                        @if ($activeVersion->risk_rules)
                            <div>
                                <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-amber-700">
                                    <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                                    Risk
                                </p>
                                <p class="mt-1.5 whitespace-pre-wrap text-slate-600">{{ $activeVersion->risk_rules }}</p>
                            </div>
                        @endif
                        @if (! $activeVersion->entry_rules && ! $activeVersion->exit_rules && ! $activeVersion->risk_rules)
                            <p class="text-slate-500">No rules documented yet for this version.</p>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Versions list --}}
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

            {{-- AN-2 Strategy evolution insight panel --}}
            @livewire('insights.strategy-evolution-panel', ['strategy' => $strategy], key('strategy-evolution-' . $strategy->id))

            @livewire('strategies.publish-version-form', ['strategy' => $strategy])

        </aside>
    </div>

    {{-- Recent lessons --}}
    @if ($recentReviews->isNotEmpty())
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-sky-50 text-sky-600 ring-1 ring-sky-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 4.804A7.968 7.968 0 005.5 4c-1.255 0-2.443.29-3.5.804v10A7.969 7.969 0 015.5 14c1.669 0 3.218.51 4.5 1.385A7.962 7.962 0 0114.5 14c1.255 0 2.443.29 3.5.804v-10A7.968 7.968 0 0014.5 4c-1.255 0-2.443.29-3.5.804V12a1 1 0 11-2 0V4.804z"/></svg>
                    </span>
                    <h3 class="text-base font-semibold text-slate-900">Recent lessons</h3>
                </div>
                <a href="{{ route('executions.index') }}" wire:navigate class="text-xs font-semibold text-primary-600 hover:text-primary-700">View all</a>
            </header>
            <ul class="divide-y divide-slate-100">
                @foreach ($recentReviews as $review)
                    @php
                        $exec   = $review->execution;
                        $rPnl   = $exec?->realized_pnl !== null ? (string) $exec->realized_pnl : null;
                        $rWin   = $rPnl !== null && bccomp($rPnl, '0', 8) > 0;
                        $rLoss  = $rPnl !== null && bccomp($rPnl, '0', 8) < 0;
                        $rCls   = $rWin ? 'text-emerald-600' : ($rLoss ? 'text-rose-600' : 'text-slate-500');
                        $rSign  = $rWin ? '+' : '';
                    @endphp
                    <li class="flex items-center justify-between gap-4 px-6 py-4">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-900">{{ $exec?->symbol ?? '—' }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                {{ optional($exec?->closed_at)->format('M j, Y') }}
                                · reviewed {{ optional($review->last_submitted_at)->diffForHumans() }}
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-3">
                            @if ($rPnl !== null)
                                <span class="font-mono text-sm font-semibold tabular-nums {{ $rCls }}">{{ $rSign . $fmt($rPnl) }}</span>
                            @endif
                            @if ($exec)
                                <a href="{{ route('executions.show', $exec) }}" wire:navigate class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                                    Review
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-400"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                                </a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

</div>
