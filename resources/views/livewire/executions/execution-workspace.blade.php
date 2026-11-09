@php
    use App\Domain\Execution\Enums\LegKind;
    use App\Domain\Execution\Support\PnlCalculator;
    use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
    use App\Domain\Behavior\Enums\BehavioralSignalStatus;
    use App\Domain\Review\Enums\ExecutionReviewStatus;

    $fmt = static fn (?string $v): string => $v === null ? '—' : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');

    $signed = static function (?string $v) use ($fmt): string {
        if ($v === null) return '—';
        $cmp = bccomp($v, '0', 8);
        $prefix = $cmp > 0 ? '+' : '';
        return $prefix.$fmt($v);
    };

    $pnlTone = static function (?string $v): string {
        if ($v === null) return 'text-slate-900';
        $cmp = bccomp($v, '0', 8);
        return $cmp > 0 ? 'text-emerald-600' : ($cmp < 0 ? 'text-rose-600' : 'text-slate-900');
    };

    // Per-leg realized PnL from canonical metrics.
    $realizationByLegId = [];
    foreach ($metrics->legRealizations as $r) {
        if ($r->legId !== null) {
            $realizationByLegId[$r->legId] = $r->grossPnl;
        }
    }

    // Visual mapping per leg kind: dot color + label color + glyph.
    $legVisual = [
        LegKind::Entry->value       => ['dot' => 'bg-primary-500',   'label' => 'text-primary-700',   'icon' => '▲'],
        LegKind::ScaleIn->value     => ['dot' => 'bg-emerald-500',   'label' => 'text-emerald-700',   'icon' => '＋'],
        LegKind::PartialExit->value => ['dot' => 'bg-amber-500',     'label' => 'text-amber-700',     'icon' => '−'],
        LegKind::Exit->value        => ['dot' => 'bg-slate-700',     'label' => 'text-slate-700',     'icon' => '■'],
        LegKind::Stop->value        => ['dot' => 'bg-rose-500',      'label' => 'text-rose-700',      'icon' => '⊗'],
        LegKind::Target->value      => ['dot' => 'bg-emerald-600',   'label' => 'text-emerald-700',   'icon' => '◎'],
    ];

    $orderedLegs = $execution->legs->sortBy([
        ['executed_at', 'asc'],
        ['id', 'asc'],
    ])->values();

    // Attach behavioral signals to the leg that fired right before they were detected.
    $signalsByLegId = [];
    foreach ($signals as $signal) {
        if ($signal->status === BehavioralSignalStatus::Rejected
            || $signal->status === BehavioralSignalStatus::Superseded) {
            continue;
        }
        if ($signal->detected_at === null || $orderedLegs->isEmpty()) {
            continue;
        }
        $attachedLegId = null;
        foreach ($orderedLegs as $leg) {
            if ($leg->executed_at !== null && $leg->executed_at->lte($signal->detected_at)) {
                $attachedLegId = $leg->id;
            }
        }
        if ($attachedLegId !== null) {
            $signalsByLegId[$attachedLegId][] = $signal;
        }
    }

    $signalLabel = static fn ($s) => ucwords(str_replace('_', ' ', $s->type->value));

    $severityRank = static fn (?BehavioralSignalSeverity $sev): int => match ($sev) {
        BehavioralSignalSeverity::Critical => 5,
        BehavioralSignalSeverity::High     => 4,
        BehavioralSignalSeverity::Medium   => 3,
        BehavioralSignalSeverity::Low      => 2,
        BehavioralSignalSeverity::Info     => 1,
        default                            => 0,
    };

    $severityDot = static fn (?BehavioralSignalSeverity $sev): string => match ($sev) {
        BehavioralSignalSeverity::Critical,
        BehavioralSignalSeverity::High     => 'bg-rose-500',
        BehavioralSignalSeverity::Medium   => 'bg-amber-500',
        BehavioralSignalSeverity::Low      => 'bg-sky-500',
        default                            => 'bg-slate-400',
    };

    $severityRow = static fn (?BehavioralSignalSeverity $sev): string => match ($sev) {
        BehavioralSignalSeverity::Critical,
        BehavioralSignalSeverity::High     => 'border-l-rose-400',
        BehavioralSignalSeverity::Medium   => 'border-l-amber-400',
        BehavioralSignalSeverity::Low      => 'border-l-sky-400',
        default                            => 'border-l-slate-300',
    };

    $tierShort = static fn (string $tier): string => match ($tier) {
        'mechanical'           => 'M',
        'behavioral_inference' => 'B',
        'psychological'        => 'P',
        default                => '·',
    };

    $group = $execution->executionGroup;
    $review = $execution->executionReview;
    $isPaper = $execution->execution_environment->value === 'paper';
    $reviewNeeded = $isClosed && (! $review || $review->status === ExecutionReviewStatus::Draft);

    // Plan-vs-actual deviation indicators.
    $plannedQty = $execution->planned_quantity !== null ? (string) $execution->planned_quantity : null;
    $totalQty   = $metrics->totalQuantity;
    $qtyDeviation = null;
    if ($plannedQty !== null && bccomp($plannedQty, '0', 8) > 0) {
        // Negative = under-sized, positive = over-sized vs plan.
        $qtyDeviation = bcsub($totalQty, $plannedQty, 8);
    }

    // Merged timeline — legs + evidence + AN-2 replay insight footnotes
    // interleaved by timestamp.
    $timelineItems = collect();
    foreach ($orderedLegs as $leg) {
        $timelineItems->push([
            'type' => 'leg',
            'at'   => $leg->executed_at,
            'item' => $leg,
        ]);
    }
    foreach (($evidence ?? collect()) as $ev) {
        $timelineItems->push([
            'type' => 'evidence',
            'at'   => $ev->captured_at,
            'item' => $ev,
        ]);
    }

    // AN-2 step 8: timeline-contextual replay insights. Three placement
    // rules:
    //   - BehavioralSignalContextCard → just after the matching signal's
    //     detected_at, so it reads as a footnote to the signal moment.
    //   - ExecutionVsHistoryCard / HoldDurationVsHistoryCard → terminal
    //     footnotes one and two seconds after closed_at — keeps stable
    //     ordering at the end of the timeline.
    if ($isClosed && ! empty($insightCards ?? [])) {
        $signalCardsByType = [];
        foreach ($insightCards as $card) {
            if ($card instanceof \App\Domain\Insights\Cards\BehavioralSignalContextCard) {
                $signalCardsByType[$card->signalType->value] = $card;
            }
        }
        $seenSignalTypes = [];
        foreach ($signals as $signal) {
            $key = $signal->type->value;
            if (! isset($signalCardsByType[$key]) || isset($seenSignalTypes[$key])) {
                continue;
            }
            $seenSignalTypes[$key] = true;
            $at = $signal->detected_at?->addSecond();
            if ($at === null) {
                continue;
            }
            $timelineItems->push([
                'type' => 'insight_signal',
                'at'   => $at,
                'item' => $signalCardsByType[$key],
            ]);
        }

        if ($execution->closed_at !== null) {
            $offset = 1;
            foreach ($insightCards as $card) {
                $isSummary = $card instanceof \App\Domain\Insights\Cards\ExecutionVsHistoryCard
                    || $card instanceof \App\Domain\Insights\Cards\HoldDurationVsHistoryCard;
                if (! $isSummary) {
                    continue;
                }
                $timelineItems->push([
                    'type' => 'insight_summary',
                    'at'   => $execution->closed_at->addSeconds($offset),
                    'item' => $card,
                ]);
                $offset++;
            }
        }
    }

    $timelineItems = $timelineItems
        ->sortBy(fn ($i) => $i['at']?->getTimestamp() ?? PHP_INT_MAX)
        ->values();

    $evidenceCategoryTone = static fn ($cat): string => match ($cat?->value) {
        'setup'      => 'bg-sky-100 text-sky-700',
        'entry'      => 'bg-primary-100 text-primary-700',
        'adjustment' => 'bg-emerald-100 text-emerald-700',
        'hedge'      => 'bg-violet-100 text-violet-700',
        'exit'       => 'bg-slate-200 text-slate-700',
        'mistake'    => 'bg-rose-100 text-rose-700',
        'review'     => 'bg-amber-100 text-amber-700',
        default      => 'bg-slate-100 text-slate-600',
    };
@endphp

<div class="space-y-6">

    {{-- Breadcrumb --}}
    <nav class="flex items-center gap-2 text-xs text-slate-500">
        <a href="{{ route('executions.index') }}" wire:navigate class="hover:text-slate-700">Executions</a>
        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-300"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
        <span class="font-medium text-slate-700">#{{ $execution->id }}</span>
    </nav>

    @if (session('status'))
        <div class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <svg viewBox="0 0 20 20" fill="currentColor" class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            <span>{{ session('status') }}</span>
        </div>
    @endif

    {{-- =========================================================
         EXECUTION HEADER
         ========================================================= --}}
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-col gap-5 px-6 py-5 lg:flex-row lg:items-start lg:justify-between">
            <div class="space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">{{ $execution->symbol }}</h1>
                    <x-direction-badge :direction="$execution->direction" />
                    <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">{{ strtoupper($execution->market->value) }}</span>
                    <x-execution-status-badge :status="$execution->status" />
                    <x-trade-source-badges :execution="$execution" />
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
                        <a href="{{ route('groups.show', $group) }}" class="inline-flex items-center gap-1 rounded-full bg-primary-50 px-2 py-0.5 text-[11px] font-semibold text-primary-700 ring-1 ring-primary-100 hover:bg-primary-100">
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
                @php $sentinelUrl = \App\Domain\Execution\Support\SentinelLink::forExecution($execution); @endphp
                @if ($sentinelUrl || $execution->currency || $execution->plan_recorded)
                    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-500">
                        @if ($sentinelUrl)
                            <a href="{{ $sentinelUrl }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 font-semibold text-white hover:bg-slate-700"
                               title="Opens the local Sentinel viewer at this trade: the candles, your fills and a point-in-time replay. Works on the machine running Sentinel.">Analyze in Sentinel ↗</a>
                        @endif
                        @if ($execution->currency)
                            <span class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-600">P&amp;L in {{ $execution->currency }}</span>
                        @endif
                        @if ($execution->plan_recorded === \App\Domain\Execution\Models\StrategyExecution::PLAN_RECORDED_AFTER_TRADE)
                            <span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700" title="Logged after the trade: planned time = entry fill time; the time the stop was set is unknown">Logged after the trade · stop time unknown</span>
                        @endif
                    </div>
                @endif
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-500">
                    @if ($execution->opened_at)
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                            Started <span class="font-mono tabular-nums text-slate-700">{{ $execution->localTime($execution->opened_at)->format('M j · H:i') }}</span>
                        </span>
                    @endif
                    @if ($execution->closed_at)
                        <span class="inline-flex items-center gap-1.5">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                            Closed <span class="font-mono tabular-nums text-slate-700">{{ $execution->localTime($execution->closed_at)->format('M j · H:i') }}</span>
                        </span>
                    @endif
                    @if ($metrics->executionDurationMinutes !== null && $metrics->executionDurationMinutes > 0)
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">Held {{ $metrics->executionDurationMinutes }} min</span>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 lg:min-w-[460px]">
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Open Qty</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums text-slate-900">{{ $fmt($metrics->openQuantity) }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Closed Qty</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums text-slate-900">{{ $fmt($metrics->closedQuantity) }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Realized P&L</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums {{ $pnlTone($metrics->grossPnl) }}">{{ $signed($metrics->grossPnl) }}</p>
                </div>
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Net P&L</p>
                    <p class="mt-0.5 font-mono text-lg font-semibold tabular-nums {{ $pnlTone($metrics->netPnl) }}">{{ $signed($metrics->netPnl) }}</p>
                    <p class="mt-0.5 text-[10px] uppercase tracking-wider text-slate-400">Fees {{ $fmt($metrics->totalFees) }}</p>
                </div>
            </div>
        </div>
    </section>

    {{-- =========================================================
         REVIEW TRANSITION BANNER (closed + no submitted review)
         ========================================================= --}}
    @if ($reviewNeeded)
        <div class="flex flex-col gap-3 rounded-2xl border border-sky-200 bg-sky-50/60 px-5 py-4 text-sm text-sky-900 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-start gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white text-sky-600 ring-1 ring-sky-200">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5"><path d="M9 2a1 1 0 000 2h2a1 1 0 100-2H9z"/><path fill-rule="evenodd" d="M4 5a2 2 0 012-2 3 3 0 003 3h2a3 3 0 003-3 2 2 0 012 2v11a2 2 0 01-2 2H6a2 2 0 01-2-2V5zm3 4a1 1 0 100 2h6a1 1 0 100-2H7zm0 4a1 1 0 100 2h6a1 1 0 100-2H7z" clip-rule="evenodd"/></svg>
                </span>
                <div>
                    <p class="font-semibold">Capture lesson before moving on</p>
                    <p class="text-xs text-sky-800/80">Closing the loop now keeps the behavioral data honest. Takes under a minute.</p>
                </div>
            </div>
            <a href="{{ route('executions.review', $execution) }}" wire:navigate
                class="inline-flex min-h-[40px] items-center justify-center gap-2 rounded-lg bg-sky-600 px-4 py-2 text-xs font-semibold text-white shadow-sm hover:bg-sky-500 focus:outline-none focus:ring-2 focus:ring-sky-400 focus:ring-offset-2">
                Review execution
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
            </a>
        </div>
    @endif

    {{-- =========================================================
         OUTCOME CARD (historical only — surfaced above the timeline)
         ========================================================= --}}
    @if ($execution->legs->contains('fees_pending', true))
        @livewire('executions.pending-fees-form', ['execution' => $execution], key('pending-fees-'.$execution->id))
    @endif
    @if ($isClosed)
        @php
            $pnlIsWin  = PnlCalculator::isWin((string) ($execution->realized_pnl ?? '0'));
            $pnlIsLoss = PnlCalculator::isLoss((string) ($execution->realized_pnl ?? '0'));
        @endphp
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg ring-1 {{ $pnlIsWin ? 'bg-emerald-50 text-emerald-600 ring-emerald-100' : ($pnlIsLoss ? 'bg-rose-50 text-rose-600 ring-rose-100' : 'bg-slate-50 text-slate-500 ring-slate-100') }}">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16z" clip-rule="evenodd"/></svg>
                    </span>
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Outcome</h2>
                        <p class="text-xs text-slate-500">{{ $pnlIsWin ? 'Winner' : ($pnlIsLoss ? 'Loser' : 'Breakeven') }}</p>
                    </div>
                </div>
            </header>
            <div class="grid grid-cols-1 gap-4 px-6 py-5 sm:grid-cols-3">
                <x-stat-card :label="'Realized P&L'.($execution->currency ? ' ('.$execution->currency.')' : '').($execution->legs->contains('fees_pending', true) ? ' · before fees' : '')"
                    :tone="$pnlIsWin ? 'long' : ($pnlIsLoss ? 'short' : 'default')"
                    :value="$signed((string) $execution->realized_pnl)"
                    :meta="'Net: '.$signed($metrics->netPnl)" />
                <x-stat-card label="R-Multiple"
                    :value="$execution->realized_r !== null ? $execution->realized_r.'R' : '—'"
                    :meta="$execution->realized_r !== null ? 'Versus planned risk' : 'No stop set'" />
                <x-stat-card label="Legs"
                    :value="(string) $execution->legs->count()"
                    :meta="$metrics->winningLegsCount.' win · '.$metrics->losingLegsCount.' loss'" />
            </div>
            @if ($latestLesson && $latestLesson->lesson_learned)
                <div class="border-t border-slate-100 bg-slate-50/50 px-6 py-4">
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Latest lesson</p>
                    <p class="mt-1.5 text-sm italic text-slate-700">“{{ \Illuminate\Support\Str::limit($latestLesson->lesson_learned, 280) }}”</p>
                </div>
            @endif
        </section>
    @elseif ($isCancelled)
        <div class="flex items-center justify-center gap-3 rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-sm text-slate-500">
            Execution cancelled — never entered the market.
        </div>
    @elseif ($isAbandoned)
        <div class="flex items-center justify-center gap-3 rounded-2xl border border-dashed border-amber-300 bg-amber-50 px-6 py-10 text-sm text-amber-800">
            Execution abandoned mid-trade. No realized P&amp;L recorded.
        </div>
    @endif

    {{-- =========================================================
         INLINE ACTION TICKET (active only)
         ========================================================= --}}
    @if ($isPlanned)
        @livewire('executions.open-execution-form', ['execution' => $execution], key('open-form-'.$execution->id))
    @elseif ($isActive)
        @livewire('executions.execution-action-ticket', [
            'execution' => $execution,
            'openQuantityHint' => $openQuantityHint,
        ], key('ticket-'.$execution->id))
    @endif

    {{-- =========================================================
         MAIN GRID
         ========================================================= --}}
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">

        {{-- ----- MAIN COLUMN ----- --}}
        <div class="space-y-6 lg:col-span-2">

            {{-- LEG TIMELINE — compact rows --}}
            <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div class="flex items-center gap-2">
                        <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-slate-600 ring-1 ring-slate-200">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 2a1 1 0 011 1v4h4a1 1 0 110 2h-4v8a1 1 0 11-2 0V9H5a1 1 0 010-2h4V3a1 1 0 011-1z" clip-rule="evenodd"/></svg>
                        </span>
                        <div>
                            <h2 class="text-base font-semibold text-slate-900">Leg timeline</h2>
                            <p class="text-xs text-slate-500">{{ $isActive ? 'Live ledger' : 'Replay narrative' }}</p>
                        </div>
                    </div>
                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600 tabular-nums">{{ $orderedLegs->count() }} {{ Str::plural('leg', $orderedLegs->count()) }}</span>
                </header>

                @if ($timelineItems->isEmpty())
                    <div class="px-6 py-10 text-center">
                        <p class="text-sm font-medium text-slate-800">No legs yet</p>
                        <p class="mt-1 text-sm text-slate-500">
                            @if ($isPlanned)
                                Open this execution to record the entry leg.
                            @else
                                The first fill will appear here as soon as it's recorded.
                            @endif
                        </p>
                    </div>
                @else
                    <ol class="relative px-6 py-5">
                        <span class="absolute left-[31px] top-6 bottom-6 w-px bg-slate-200" aria-hidden="true"></span>
                        @foreach ($timelineItems as $entry)
                            @if ($entry['type'] === 'leg')
                                @php
                                    $leg = $entry['item'];
                                    $v = $legVisual[$leg->kind->value] ?? $legVisual[LegKind::Exit->value];
                                    $realized = $realizationByLegId[$leg->id] ?? null;
                                    $legSignals = collect($signalsByLegId[$leg->id] ?? [])
                                        ->sortByDesc(fn ($s) => $severityRank($s->severity))
                                        ->values();
                                    $topSignals = $legSignals->take(2);
                                    $extraSignalCount = max(0, $legSignals->count() - 2);
                                    $topSeverity = $legSignals->first()?->severity;
                                    $rowBorder = $legSignals->isNotEmpty() ? $severityRow($topSeverity) : 'border-l-transparent';
                                @endphp
                                <li class="relative flex gap-4 py-2.5 last:pb-0">
                                    {{-- Dot --}}
                                    <div class="relative flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white">
                                        <span class="flex h-6 w-6 items-center justify-center rounded-full text-[12px] font-bold text-white {{ $v['dot'] }}" title="{{ str_replace('_', ' ', $leg->kind->value) }}">{{ $v['icon'] }}</span>
                                    </div>

                                    {{-- Body — single compact line --}}
                                    <div class="min-w-0 flex-1 rounded-lg border-l-2 {{ $rowBorder }} py-1 pl-3">
                                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                            <span class="font-mono text-xs tabular-nums text-slate-500">{{ optional($execution->localTime($leg->executed_at))->format('M j · H:i') }}</span>
                                            <span class="text-[11px] font-semibold uppercase tracking-wider {{ $v['label'] }}">{{ str_replace('_', ' ', $leg->kind->value) }}</span>
                                            <span class="font-mono text-sm tabular-nums text-slate-900">
                                                <span class="text-slate-400">{{ $leg->kind->isOpening() ? '+' : '−' }}</span>{{ $fmt((string) $leg->quantity) }}
                                                <span class="text-slate-400">@</span>{{ $fmt((string) $leg->price) }}
                                            </span>
                                            @if ($leg->fees !== null && bccomp((string) $leg->fees, '0', 8) > 0)
                                                <span class="text-xs text-slate-400">· fees {{ $fmt((string) $leg->fees) }}</span>
                                            @endif
                                            @if ($leg->kind->isClosing() && $realized !== null)
                                                <span class="ml-auto font-mono text-sm font-semibold tabular-nums {{ $pnlTone($realized) }}">{{ $signed($realized) }}</span>
                                            @endif
                                        </div>

                                        @if ($leg->notes)
                                            <p class="mt-1 truncate text-xs text-slate-500">“{{ $leg->notes }}”</p>
                                        @endif

                                        @if ($legSignals->isNotEmpty())
                                            <div class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                                                @foreach ($topSignals as $signal)
                                                    <span class="inline-flex items-center gap-1 text-[11px] font-medium text-slate-600">
                                                        <span class="h-1.5 w-1.5 rounded-full {{ $severityDot($signal->severity) }}"></span>
                                                        {{ $signalLabel($signal) }}
                                                        <span class="text-[9px] uppercase text-slate-400">{{ $tierShort($signal->tier->value) }}</span>
                                                    </span>
                                                @endforeach
                                                @if ($extraSignalCount > 0)
                                                    <span class="inline-flex items-center rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-500">+{{ $extraSignalCount }} more</span>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @elseif ($entry['type'] === 'evidence')
                                @php $ev = $entry['item']; @endphp
                                <li class="relative flex gap-4 py-2.5 last:pb-0">
                                    {{-- Camera dot for evidence --}}
                                    <div class="relative flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white">
                                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-amber-500 text-[11px] font-bold text-white" title="Evidence">
                                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M4 5h2.5l1-1.5h5l1 1.5H16a1 1 0 011 1v9a1 1 0 01-1 1H4a1 1 0 01-1-1V6a1 1 0 011-1zm6 9a3.5 3.5 0 100-7 3.5 3.5 0 000 7zm0-1.75a1.75 1.75 0 110-3.5 1.75 1.75 0 010 3.5z" clip-rule="evenodd"/></svg>
                                        </span>
                                    </div>

                                    <div class="min-w-0 flex-1 rounded-lg border-l-2 border-l-amber-200 py-1 pl-3">
                                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                            <span class="font-mono text-xs tabular-nums text-slate-500">{{ optional($ev->captured_at)->format('M j · H:i') }}</span>
                                            <span class="inline-flex items-center rounded-full px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider {{ $evidenceCategoryTone($ev->category) }}">{{ $ev->category->label() }}</span>
                                            <span class="text-[11px] text-slate-500">screenshot</span>
                                        </div>
                                        <div class="mt-2 flex items-start gap-3">
                                            @if ($ev->isImage())
                                                <a href="{{ route('evidence.file', $ev) }}" target="_blank" rel="noopener" class="block h-16 w-24 shrink-0 overflow-hidden rounded-md ring-1 ring-slate-200">
                                                    <img src="{{ route('evidence.file', $ev) }}" alt="{{ $ev->caption ?? $ev->original_name }}"
                                                        class="h-full w-full object-cover" loading="lazy">
                                                </a>
                                            @endif
                                            @if ($ev->caption)
                                                <p class="text-xs text-slate-600">“{{ $ev->caption }}”</p>
                                            @endif
                                        </div>
                                    </div>
                                </li>
                            @elseif ($entry['type'] === 'insight_signal' || $entry['type'] === 'insight_summary')
                                @php
                                    /** @var \App\Domain\Insights\Cards\InsightCard $card */
                                    $card = $entry['item'];
                                    $isSummary = $entry['type'] === 'insight_summary';
                                @endphp
                                {{-- Quiet "footnote" styling so insights don't compete with leg/evidence rows --}}
                                <li class="relative flex gap-4 py-2 last:pb-0">
                                    <div class="relative flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white">
                                        <span class="flex h-5 w-5 items-center justify-center rounded-full bg-white text-[10px] font-bold text-sky-500 ring-1 ring-sky-200" title="Replay insight">
                                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path d="M11 3a1 1 0 10-2 0v1a6 6 0 00-3.546 10.764l-.66 1.585a1 1 0 101.846.768l.553-1.327A5.97 5.97 0 0010 16a5.97 5.97 0 002.807-.21l.553 1.327a1 1 0 101.846-.768l-.66-1.585A6 6 0 0011 4V3zm-1 11a4 4 0 110-8 4 4 0 010 8z"/></svg>
                                        </span>
                                    </div>
                                    <div class="min-w-0 flex-1 rounded-lg border-l-2 {{ $isSummary ? 'border-l-slate-300' : 'border-l-sky-200' }} bg-slate-50/60 py-1.5 pl-3 pr-3">
                                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5">
                                            <span class="text-[10px] font-semibold uppercase tracking-wider text-sky-600">{{ $isSummary ? 'context' : 'signal context' }}</span>
                                            <span class="text-[11px] font-semibold text-slate-700">{{ $card->title }}</span>
                                            @if ($card->sufficientSample)
                                                <span class="ml-auto inline-flex items-center rounded-full bg-emerald-50 px-1.5 py-0.5 text-[9px] font-semibold uppercase tracking-wider text-emerald-700 ring-1 ring-emerald-100">n={{ $card->baseline->sampleSize }}</span>
                                            @else
                                                <span class="ml-auto inline-flex items-center rounded-full bg-slate-100 px-1.5 py-0.5 text-[9px] font-semibold uppercase tracking-wider text-slate-500 ring-1 ring-slate-200">n={{ $card->baseline->sampleSize }} · need {{ $card->minSampleSize }}</span>
                                            @endif
                                        </div>
                                        <p class="mt-0.5 text-xs leading-snug text-slate-600">{{ $card->observation }}</p>
                                    </div>
                                </li>
                            @endif
                        @endforeach
                    </ol>
                @endif
            </section>

            {{-- Add Linked / Hedge — lower-frequency, keeps the expand pattern --}}
            @if ($isPlanned || $isActive)
                @livewire('executions.add-linked-execution-form', ['execution' => $execution], key('linked-form-'.$execution->id))
            @endif

            {{-- Evidence (Phase E-1) --}}
            @livewire('executions.evidence-uploader', ['execution' => $execution], key('evidence-'.$execution->id))

            {{-- Journal entry --}}
            @livewire('journal.journal-entry-form', ['execution' => $execution], key('journal-'.$execution->id))
        </div>

        {{-- ----- SIDEBAR ----- --}}
        <aside class="space-y-4">

            {{-- Plan vs Actual (merged) --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">
                        <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                        Plan vs Actual
                    </div>
                    @if ($qtyDeviation !== null && bccomp($qtyDeviation, '0', 8) !== 0)
                        @php
                            $devOver = bccomp($qtyDeviation, '0', 8) > 0;
                        @endphp
                        <span @class([
                            'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1',
                            'bg-rose-50 text-rose-700 ring-rose-100' => $devOver,
                            'bg-amber-50 text-amber-700 ring-amber-100' => ! $devOver,
                        ])>
                            {{ $devOver ? '↑' : '↓' }} {{ $signed($qtyDeviation) }} qty
                        </span>
                    @endif
                </header>
                <div class="px-5 py-4">
                    <div class="grid grid-cols-3 gap-x-3 gap-y-2 text-xs">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400"></div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Plan</div>
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-slate-400">Actual</div>

                        <div class="text-slate-500">Quantity</div>
                        <div class="font-mono tabular-nums text-slate-900"><x-num :value="$execution->planned_quantity" /></div>
                        <div class="font-mono tabular-nums text-slate-900">{{ $fmt($metrics->totalQuantity) }}</div>

                        <div class="text-slate-500">Open / Closed</div>
                        <div class="font-mono text-[11px] tabular-nums text-slate-400">—</div>
                        <div class="font-mono text-[11px] tabular-nums text-slate-700">{{ $fmt($metrics->openQuantity) }} / {{ $fmt($metrics->closedQuantity) }}</div>

                        <div class="text-slate-500">Entry</div>
                        <div class="font-mono tabular-nums text-slate-900"><x-num :value="$execution->planned_entry" /></div>
                        <div class="font-mono tabular-nums text-slate-400">—</div>

                        <div class="text-slate-500">Stop</div>
                        <div class="font-mono tabular-nums text-rose-600"><x-num :value="$execution->planned_stop" /></div>
                        <div class="font-mono tabular-nums text-slate-400">—</div>

                        <div class="text-slate-500">Target</div>
                        <div class="font-mono tabular-nums text-emerald-600"><x-num :value="$execution->planned_target" /></div>
                        <div class="font-mono tabular-nums text-slate-400">—</div>

                        <div class="text-slate-500">Fees</div>
                        <div class="font-mono tabular-nums text-slate-400">—</div>
                        <div class="font-mono tabular-nums text-slate-700">{{ $fmt($metrics->totalFees) }}</div>
                    </div>
                </div>
                <div class="border-t border-slate-100 bg-slate-50/50 px-5 py-2 text-[11px] text-slate-500">
                    Planned <span class="font-mono tabular-nums text-slate-700">{{ optional($execution->planned_at)->format('M j · H:i') }}</span>
                </div>
            </section>

            {{-- Behavioral signals (single anchor — full list lives here) --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
                    <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 text-amber-500"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495z" clip-rule="evenodd"/></svg>
                        Behavioral signals
                    </div>
                    @php
                        $visibleSignals = $signals->filter(fn ($s) => $s->status !== BehavioralSignalStatus::Rejected && $s->status !== BehavioralSignalStatus::Superseded);
                    @endphp
                    @if ($visibleSignals->isNotEmpty())
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold tabular-nums text-slate-600">{{ $visibleSignals->count() }}</span>
                    @endif
                </header>
                @if ($visibleSignals->isEmpty())
                    <div class="px-5 py-6 text-center text-xs text-slate-500">
                        None yet. Signals replay automatically as legs are recorded.
                    </div>
                @else
                    <ul class="divide-y divide-slate-100">
                        @foreach ($visibleSignals as $signal)
                            <li class="flex items-start gap-3 px-5 py-3">
                                <span class="mt-1 inline-flex h-2 w-2 shrink-0 rounded-full {{ $severityDot($signal->severity) }}"></span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-semibold text-slate-800">{{ $signalLabel($signal) }}</p>
                                    <p class="mt-0.5 text-[11px] uppercase tracking-wider text-slate-400">
                                        {{ str_replace('_', ' ', $signal->category->value) }}
                                        · <span class="font-semibold">{{ $tierShort($signal->tier->value) }}</span>
                                        · {{ $signal->detected_at?->format('M j · H:i') ?? '—' }}
                                    </p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    <div class="border-t border-slate-100 bg-slate-50/50 px-5 py-2 text-[10px] text-slate-500">
                        Tier: <span class="font-semibold text-slate-700">M</span> mechanical · <span class="font-semibold text-slate-700">B</span> behavioral · <span class="font-semibold text-slate-700">P</span> psychological
                    </div>
                @endif
            </section>

            {{-- Linked positions --}}
            @if ($group)
                <section class="rounded-2xl border border-primary-100 bg-white shadow-sm ring-1 ring-primary-50">
                    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
                        <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-primary-700">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M12.586 4.586a2 2 0 112.828 2.828l-3 3a2 2 0 01-2.828 0 1 1 0 00-1.414 1.414 4 4 0 005.656 0l3-3a4 4 0 00-5.656-5.656l-1.5 1.5a1 1 0 101.414 1.414l1.5-1.5z" clip-rule="evenodd"/></svg>
                            Linked positions
                        </div>
                        <span class="text-[10px] font-semibold text-slate-500">{{ $group->executions->count() }} in group</span>
                    </header>
                    <ul class="divide-y divide-slate-100">
                        @foreach ($group->executions as $sibling)
                            <li class="flex items-center gap-2 px-5 py-2.5 text-sm">
                                @if ($sibling->id === $execution->id)
                                    <span class="h-1.5 w-1.5 rounded-full bg-primary-500"></span>
                                    <span class="font-semibold text-slate-900">{{ $sibling->symbol }}</span>
                                    <span class="ml-auto rounded-full bg-primary-50 px-2 py-0.5 text-[10px] font-semibold text-primary-700">this</span>
                                @else
                                    <a href="{{ route('executions.show', $sibling) }}" wire:navigate class="font-semibold text-slate-700 hover:text-primary-700">{{ $sibling->symbol }}</a>
                                    <x-direction-badge :direction="$sibling->direction" />
                                    @if ($sibling->realized_pnl !== null)
                                        <span class="ml-auto font-mono text-xs font-semibold tabular-nums {{ $pnlTone((string) $sibling->realized_pnl) }}">{{ $signed((string) $sibling->realized_pnl) }}</span>
                                    @else
                                        <span class="ml-auto"><x-execution-status-badge :status="$sibling->status" /></span>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <a href="{{ route('groups.show', $group) }}" class="flex items-center justify-between border-t border-slate-100 bg-slate-50/50 px-5 py-3 text-xs font-semibold text-primary-700 hover:bg-slate-50">
                        View group dashboard
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                    </a>
                </section>
            @endif

            {{-- Review card (only for closed — slimmer now that banner is up top) --}}
            @if ($isClosed)
                <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-3.5">
                        <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            Review
                        </div>
                        @if ($review)
                            @php
                                $statusTone = match ($review->status) {
                                    ExecutionReviewStatus::Submitted => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
                                    ExecutionReviewStatus::Revised   => 'bg-sky-50 text-sky-700 ring-sky-200',
                                    ExecutionReviewStatus::Archived  => 'bg-slate-100 text-slate-600 ring-slate-200',
                                    default                          => 'bg-amber-50 text-amber-700 ring-amber-200',
                                };
                            @endphp
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ring-1 {{ $statusTone }}">{{ $review->status->value }}</span>
                        @else
                            <span class="inline-flex items-center rounded-full bg-slate-50 px-2 py-0.5 text-[10px] font-bold uppercase ring-1 ring-slate-200 text-slate-500">pending</span>
                        @endif
                    </header>
                    <div class="space-y-2 px-5 py-3 text-xs text-slate-500">
                        @if ($review && $review->status !== ExecutionReviewStatus::Draft)
                            <p>Submitted {{ optional($review->last_submitted_at ?? $review->first_submitted_at)->format('M j · H:i') }}.</p>
                            <a href="{{ route('executions.review', $execution) }}" wire:navigate class="inline-flex items-center gap-1 text-[11px] font-semibold text-primary-700 hover:text-primary-800">
                                Add a revision
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                            </a>
                        @else
                            <p>Awaiting reflection.</p>
                            <a href="{{ route('executions.review', $execution) }}" wire:navigate class="inline-flex items-center gap-1 text-[11px] font-semibold text-sky-700 hover:text-sky-800">
                                Open review
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clip-rule="evenodd"/></svg>
                            </a>
                        @endif
                    </div>
                </section>
            @endif
        </aside>
    </div>
</div>
