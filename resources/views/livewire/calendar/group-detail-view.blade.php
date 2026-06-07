<div class="flex max-h-[80vh] flex-col overflow-y-auto lg:max-h-none lg:overflow-visible">

    {{-- ============================================
         Header — label, back-link, totals (sticky on scroll)
         REF-1A: "What trade am I replaying?"
         ============================================ --}}
    <header class="sticky top-0 z-10 flex items-start justify-between gap-3 border-b border-slate-100 bg-white/95 px-5 py-4 backdrop-blur">
        <div class="min-w-0">
            <button type="button" wire:click.prevent="$parent.closeCard"
                class="-ml-1 mb-1 inline-flex min-h-[28px] items-center gap-1 px-1 text-[11px] font-medium text-slate-500 hover:text-slate-800">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3">
                    <path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/>
                </svg>
                back to {{ $dateLabel }}
            </button>
            <h2 class="truncate text-base font-semibold text-slate-900">{{ $label }}</h2>
            @if (! $notFound)
                <p class="mt-0.5 text-xs text-slate-600">
                    {{ $executions->count() }} {{ $executions->count() === 1 ? 'leg' : 'legs' }}
                    @if ($rangeOpened) · opened {{ $rangeOpened->setTimezone($timezone)->format('H:i') }} @endif
                    @if ($rangeClosed) · closed {{ $rangeClosed->setTimezone($timezone)->format('H:i') }} @endif
                </p>
            @endif
        </div>
        @if (! $notFound)
            <div class="flex-shrink-0 text-right">
                <div @class([
                    'font-mono text-base font-bold tabular-nums',
                    'text-emerald-700' => $totalPnl > 0,
                    'text-rose-700' => $totalPnl < 0,
                    'text-slate-700' => $totalPnl === 0.0,
                ])>
                    {{ $totalPnl > 0 ? '+' : '' }}{{ number_format($totalPnl, 2) }}
                </div>
                @if ($avgR !== null && $executions->count() > 1)
                    <div class="text-[10px] text-slate-500 tabular-nums" title="Average R across {{ $executions->count() }} legs">
                        {{ $avgR >= 0 ? '+' : '' }}{{ number_format($avgR, 2) }} R avg
                    </div>
                @elseif ($avgR !== null)
                    <div class="text-[10px] text-slate-500 tabular-nums">{{ $avgR >= 0 ? '+' : '' }}{{ number_format($avgR, 2) }} R</div>
                @endif
            </div>
        @endif
    </header>

    @if ($notFound)
        <div class="px-5 py-8 text-center text-sm text-slate-500">
            That trade is no longer available.
        </div>
    @else

        {{-- ============================================
             Review-gap callout
             ============================================ --}}
        @if ($unreviewedCount > 0)
            <div class="border-b border-amber-100 bg-amber-50/40 px-5 py-3">
                <div class="flex items-start gap-2">
                    <span class="mt-0.5 inline-block h-1.5 w-1.5 flex-shrink-0 rounded-full bg-amber-500"></span>
                    <p class="text-xs text-amber-900">
                        {{ $unreviewedCount }} of {{ $executions->count() }}
                        {{ $executions->count() === 1 ? 'leg needs' : 'legs need' }} a review.
                    </p>
                </div>
            </div>
        @endif

        {{-- ============================================
             Latest lesson — visible immediately when present
             ============================================ --}}
        @if ($reflection?->latestLesson)
            <div class="border-b border-slate-100 px-5 py-3">
                <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Latest lesson</p>
                <p class="mt-1 text-sm text-slate-700">{{ $reflection->latestLesson }}</p>
            </div>
        @endif

        {{-- ============================================
             Timeline replay — typed event story across all legs
             REF-1A: "What happened?"
             ============================================ --}}
        @if ($timelineEvents->isNotEmpty())
            <div class="border-b border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">Timeline</p>
                <ol class="relative space-y-2 border-l border-slate-200 pl-4">
                    @foreach ($timelineEvents as $event)
                        @php
                            $whenLocal = $event->occurredAt?->setTimezone($timezone);
                            $dot = match ($event->tone) {
                                'positive'   => 'bg-emerald-500',
                                'negative'   => 'bg-rose-500',
                                'evidence'   => 'bg-violet-500',
                                'signal'     => 'bg-amber-500',
                                'reflection' => 'bg-sky-500',
                                default      => 'bg-slate-400',
                            };
                            $isFill = in_array($event->type, ['entry', 'scale_in', 'hedge', 'partial_exit', 'exit', 'stop', 'target', 'fill'], true);
                            $badge = match ($event->tone) {
                                'positive'   => 'bg-emerald-100 text-emerald-700',
                                'negative'   => 'bg-rose-100 text-rose-700',
                                'evidence'   => 'bg-violet-100 text-violet-700',
                                'signal'     => 'bg-amber-100 text-amber-700',
                                'reflection' => 'bg-sky-100 text-sky-700',
                                default      => 'bg-slate-100 text-slate-700',
                            };
                        @endphp
                        <li class="relative">
                            <span class="absolute -left-[21px] top-1.5 inline-block h-2 w-2 rounded-full ring-2 ring-white {{ $dot }}"></span>
                            <div class="flex items-start gap-3 text-[11px]">
                                <span class="w-9 flex-shrink-0 pt-0.5 font-mono text-slate-500 tabular-nums">
                                    {{ $whenLocal ? $whenLocal->format('H:i') : '—' }}
                                </span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide {{ $badge }}">{{ $event->label }}</span>
                                        @if ($isFill && $event->symbol)
                                            <span class="truncate text-slate-700">{{ $event->symbol }}</span>
                                        @endif
                                    </div>
                                    @if (! $isFill && $event->summary)
                                        <p class="mt-0.5 truncate text-slate-600">{{ $event->summary }}</p>
                                    @endif
                                </div>
                                <div class="flex-shrink-0 text-right">
                                    @if ($isFill && $event->quantity !== null && $event->price !== null)
                                        <span class="font-mono text-slate-500 tabular-nums">
                                            {{ number_format((float) $event->quantity, 0) }} @ {{ number_format((float) $event->price, 2) }}
                                        </span>
                                    @elseif ($event->type === 'evidence' && $event->isExpandable && $event->evidenceId)
                                        <a href="{{ route('evidence.file', ['evidence' => $event->evidenceId]) }}" target="_blank" rel="noopener"
                                            class="inline-block overflow-hidden rounded border border-slate-200 hover:border-slate-300">
                                            <img src="{{ route('evidence.file', ['evidence' => $event->evidenceId]) }}" alt="evidence"
                                                class="h-9 w-9 object-cover" loading="lazy" />
                                        </a>
                                    @endif
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </div>
        @endif

        {{-- ============================================
             Legs section (per-leg accordion — expandable fill detail)
             ============================================ --}}
        <div class="divide-y divide-slate-100">
            <p class="px-5 pt-3 text-[10px] font-semibold uppercase tracking-wide text-slate-500">Legs</p>
            @foreach ($executions as $exec)
                @php
                    $legPnl = (float) $exec->realized_pnl;
                    $legR = $exec->realized_r !== null ? (float) $exec->realized_r : null;
                    $closedLocal = $exec->closed_at ? \Carbon\CarbonImmutable::parse($exec->closed_at, 'UTC')->setTimezone($timezone) : null;
                    $hasReview = $exec->executionReview !== null && $exec->executionReview->current_version_id !== null;
                    $isExpanded = $expandedLegId === $exec->id;
                @endphp
                <div class="px-5 py-3">
                    <button type="button" wire:click="toggleLeg({{ $exec->id }})"
                        class="block w-full min-h-[44px] text-left">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex min-w-0 items-center gap-2">
                                <svg viewBox="0 0 20 20" fill="currentColor" @class([
                                    'h-3 w-3 transform transition',
                                    'rotate-90' => $isExpanded,
                                    'text-slate-400' => true,
                                ])><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 010-1.06L10.94 10 7.21 6.29a.75.75 0 111.06-1.06l4.25 4.24a.75.75 0 010 1.06l-4.25 4.24a.75.75 0 01-1.06 0z" clip-rule="evenodd"/></svg>
                                <span class="text-sm font-semibold text-slate-900">{{ $exec->symbol }}</span>
                                <span @class([
                                    'rounded px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide',
                                    'bg-emerald-100 text-emerald-700' => $exec->direction?->value === 'long',
                                    'bg-rose-100 text-rose-700' => $exec->direction?->value === 'short',
                                ])>{{ $exec->direction?->value }}</span>
                                @if ($closedLocal)
                                    <span class="text-[11px] text-slate-500">closed {{ $closedLocal->format('H:i') }}</span>
                                @endif
                            </div>
                            <div class="flex-shrink-0 text-right">
                                <div @class([
                                    'font-mono text-sm font-semibold tabular-nums',
                                    'text-emerald-700' => $legPnl > 0,
                                    'text-rose-700' => $legPnl < 0,
                                    'text-slate-700' => $legPnl === 0.0,
                                ])>{{ $legPnl > 0 ? '+' : '' }}{{ number_format($legPnl, 2) }}</div>
                                @if ($legR !== null)
                                    <div class="text-[10px] text-slate-500 tabular-nums">{{ $legR >= 0 ? '+' : '' }}{{ number_format($legR, 2) }} R</div>
                                @endif
                                @if (! $hasReview)
                                    <div class="mt-0.5 text-[10px] font-medium text-amber-700">review pending</div>
                                @endif
                            </div>
                        </div>
                    </button>

                    @if ($isExpanded)
                        <div class="mt-2 space-y-2 rounded-md bg-slate-50/60 p-3">
                            {{-- Fills --}}
                            @if ($exec->legs->isNotEmpty())
                                <ol class="space-y-1">
                                    @foreach ($exec->legs as $fill)
                                        @php
                                            $whenLocal = \Carbon\CarbonImmutable::parse($fill->executed_at, 'UTC')->setTimezone($timezone);
                                            $fillSide = $fill->side?->value ?? '';
                                            $fillKind = $fill->kind?->value ?? '';
                                        @endphp
                                        <li class="flex items-center gap-2 text-[11px]">
                                            <span class="w-10 font-mono text-slate-500 tabular-nums">{{ $whenLocal->format('H:i') }}</span>
                                            <span @class([
                                                'rounded px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide',
                                                'bg-emerald-100 text-emerald-700' => $fillSide === 'buy',
                                                'bg-rose-100 text-rose-700' => $fillSide === 'sell',
                                            ])>{{ $fillSide }} {{ $fillKind }}</span>
                                            <span class="ml-auto font-mono text-slate-600 tabular-nums">
                                                {{ number_format((float) $fill->quantity, 0) }} @ {{ number_format((float) $fill->price, 2) }}
                                            </span>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif

                            {{-- Review link --}}
                            <div class="flex flex-wrap gap-3 text-[11px]">
                                @if ($hasReview)
                                    <a href="{{ route('executions.review', ['execution' => $exec->id]) }}"
                                        wire:navigate
                                        class="inline-flex min-h-[36px] items-center text-slate-600 hover:text-slate-900">view review →</a>
                                @else
                                    <a href="{{ route('executions.review', ['execution' => $exec->id]) }}"
                                        wire:navigate
                                        class="inline-flex min-h-[36px] items-center font-semibold text-amber-700 hover:text-amber-800">open review →</a>
                                @endif
                                <a href="{{ route('executions.show', ['execution' => $exec->id]) }}"
                                    wire:navigate
                                    class="inline-flex min-h-[36px] items-center text-slate-600 hover:text-slate-900">leg workspace →</a>
                            </div>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- ============================================
             Behavioral signals rollup — context ("Why did it happen?")
             ============================================ --}}
        @if ($signals->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                    Signals · {{ $signals->count() }}
                </p>
                <ul class="space-y-1">
                    @foreach ($signals as $signal)
                        <li class="flex items-center gap-2 text-[11px] text-slate-600">
                            <span class="inline-block h-1.5 w-1.5 rounded-full bg-slate-400"></span>
                            <span>{{ str_replace('_', ' ', (string) ($signal->type?->value ?? $signal->type)) }}</span>
                            @if ($signal->tier)
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">{{ $signal->tier?->value ?? $signal->tier }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- ============================================
             Morning plan vs outcome — the Preparation TradePlan this trade
             idea was taken against, beside its realized result. States both
             sides; never scores the gap.
             ============================================ --}}
        @if ($tradePlanComparison)
            @php $tp = $tradePlanComparison; @endphp
            <div class="border-t border-slate-100 px-5 py-3">
                <div class="mb-2 flex items-center justify-between gap-2">
                    <p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Morning plan vs outcome</p>
                    @if ($tp->prepDateLabel)
                        <span class="text-[10px] text-slate-400">planned {{ $tp->prepDateLabel }}</span>
                    @endif
                </div>

                <div class="rounded-md border border-indigo-100 bg-indigo-50/40 p-3">
                    <div class="mb-2 flex flex-wrap items-center gap-1.5 text-[10px]">
                        <span class="font-semibold text-slate-800">{{ $tp->symbol }}</span>
                        @if ($tp->biasLabel)
                            <span class="rounded bg-white px-1.5 py-0.5 text-slate-600">bias · {{ $tp->biasLabel }}</span>
                        @endif
                        @if ($tp->conviction)
                            <span class="rounded bg-white px-1.5 py-0.5 text-slate-600">conviction · {{ $tp->conviction }}%</span>
                        @endif
                        @if ($tp->scenarioTypeLabel)
                            <span class="rounded bg-white px-1.5 py-0.5 text-slate-600">scenario · {{ $tp->scenarioTypeLabel }}</span>
                        @endif
                        @if ($tp->followedPlanLabel)
                            <span class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600">plan followed · {{ $tp->followedPlanLabel }}</span>
                        @endif
                    </div>

                    @if ($tp->hasPlannedLevels())
                        <div class="grid grid-cols-[auto_1fr_1fr] gap-x-3 gap-y-1 text-[11px]">
                            <span></span>
                            <span class="text-[10px] uppercase tracking-wide text-slate-400">Planned</span>
                            <span class="text-[10px] uppercase tracking-wide text-slate-400">Outcome</span>

                            <span class="text-slate-500">Entry</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->plannedEntry ?? '—' }}</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->actualEntry ?? '—' }}</span>

                            <span class="text-slate-500">Stop</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->plannedStop ?? '—' }}</span>
                            <span class="font-mono text-slate-400 tabular-nums">—</span>

                            <span class="text-slate-500">Target</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->plannedTarget ?? '—' }}</span>
                            <span class="font-mono text-slate-400 tabular-nums">—</span>

                            <span class="text-slate-500">Reward:risk</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->plannedRiskReward ? $tp->plannedRiskReward.'R' : '—' }}</span>
                            <span class="font-mono text-slate-700 tabular-nums">{{ $tp->realizedR ? $tp->realizedR.'R' : '—' }}</span>

                            <span class="text-slate-500">Result</span>
                            <span class="font-mono text-slate-400 tabular-nums">—</span>
                            <span class="font-mono tabular-nums {{ $tp->realizedPnl !== null && (float) str_replace(',', '', $tp->realizedPnl) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $tp->realizedPnl ?? '—' }}</span>
                        </div>
                    @else
                        <p class="text-[11px] text-slate-500">No price levels were set on this plan — bias and conviction only.</p>
                    @endif
                </div>
            </div>
        @endif

        {{-- ============================================
             Plan vs Outcome — accountability ("Did I follow my plan?")
             Compact placeholder: states planned vs actual, never scores the gap.
             ============================================ --}}
        @if ($planComparisons->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">Plan vs outcome</p>
                <div class="space-y-3">
                    @foreach ($planComparisons as $plan)
                        <div class="rounded-md border border-slate-100 bg-slate-50/40 p-3">
                            <div class="mb-1.5 flex items-center justify-between gap-2">
                                <span class="text-xs font-semibold text-slate-800">{{ $plan->symbol }}</span>
                                @if ($plan->followedPlanLabel)
                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-600">plan followed · {{ $plan->followedPlanLabel }}</span>
                                @endif
                            </div>
                            @if ($plan->hasPlan())
                                <div class="grid grid-cols-[auto_1fr_1fr] gap-x-3 gap-y-1 text-[11px]">
                                    <span></span>
                                    <span class="text-[10px] uppercase tracking-wide text-slate-400">Planned</span>
                                    <span class="text-[10px] uppercase tracking-wide text-slate-400">Actual</span>

                                    <span class="text-slate-500">Entry</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->plannedEntry ?? '—' }}</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->actualEntry ?? '—' }}</span>

                                    <span class="text-slate-500">Stop</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->plannedStop ?? '—' }}</span>
                                    <span class="font-mono text-slate-400 tabular-nums">—</span>

                                    <span class="text-slate-500">Target</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->plannedTarget ?? '—' }}</span>
                                    <span class="font-mono text-slate-400 tabular-nums">—</span>

                                    <span class="text-slate-500">Quantity</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->plannedQuantity ?? '—' }}</span>
                                    <span class="font-mono text-slate-700 tabular-nums">{{ $plan->actualQuantity ?? '—' }}</span>
                                </div>
                            @else
                                <p class="text-[11px] text-slate-500">No plan figures were captured for this leg.</p>
                            @endif
                            @if ($plan->mistakeLabel)
                                <p class="mt-1.5 text-[11px] text-slate-600">Noted in review · {{ $plan->mistakeLabel }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- ============================================
             Reflection summary — "What should I learn?"
             ============================================ --}}
        @if ($reflection?->hasContent())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">Reflection</p>

                <div class="flex flex-wrap items-center gap-2 text-[11px]">
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-600">
                        {{ $reflection->reviewedLegCount }} reviewed
                    </span>
                    @if ($reflection->unreviewedLegCount > 0)
                        <span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">
                            {{ $reflection->unreviewedLegCount }} pending
                        </span>
                    @endif
                    @if ($reflection->followedPlanLabel)
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-600">plan followed · {{ $reflection->followedPlanLabel }}</span>
                    @endif
                    @if ($reflection->dominantEmotionLabel)
                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-600">emotion · {{ $reflection->dominantEmotionLabel }}</span>
                    @endif
                </div>

                @if ($reflection->mistakeLabels->isNotEmpty() || $reflection->strengthLabels->isNotEmpty())
                    <div class="mt-2 flex flex-wrap gap-1.5 text-[10px]">
                        @foreach ($reflection->strengthLabels as $strength)
                            <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-700">+ {{ $strength }}</span>
                        @endforeach
                        @foreach ($reflection->mistakeLabels as $mistake)
                            <span class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600">noted · {{ $mistake }}</span>
                        @endforeach
                    </div>
                @endif

                @if ($reflection->journalPreviews->isNotEmpty())
                    <ul class="mt-2 space-y-1.5">
                        @foreach ($reflection->journalPreviews as $preview)
                            <li class="text-xs text-slate-600">{{ $preview }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif

        {{-- ============================================
             Evidence gallery — grouped by category
             ============================================ --}}
        @if ($evidence->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                    Evidence · {{ $evidence->count() }}
                </p>
                <div class="space-y-3">
                    @foreach ($evidenceGroups as $groupLabel => $items)
                        <div>
                            <p class="mb-1 text-[10px] font-medium text-slate-400">{{ $groupLabel }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($items as $item)
                                    @if ($item->isImage())
                                        <a href="{{ route('evidence.file', ['evidence' => $item->id]) }}" target="_blank" rel="noopener"
                                            class="block overflow-hidden rounded border border-slate-200 hover:border-slate-300"
                                            title="{{ $item->caption ?: $item->original_name }}">
                                            <img src="{{ route('evidence.file', ['evidence' => $item->id]) }}" alt="evidence"
                                                class="h-14 w-14 object-cover" loading="lazy" />
                                        </a>
                                    @else
                                        <a href="{{ route('evidence.file', ['evidence' => $item->id]) }}" target="_blank" rel="noopener"
                                            class="inline-flex items-center gap-1 rounded border border-slate-200 px-2 py-1 text-[11px] text-slate-600 hover:bg-slate-50">
                                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-400">
                                                <path fill-rule="evenodd" d="M3 6.75A2.75 2.75 0 015.75 4h8.5A2.75 2.75 0 0117 6.75v6.5A2.75 2.75 0 0114.25 16h-8.5A2.75 2.75 0 013 13.25v-6.5zM5.75 5.5c-.69 0-1.25.56-1.25 1.25v6.5c0 .69.56 1.25 1.25 1.25h8.5c.69 0 1.25-.56 1.25-1.25v-6.5c0-.69-.56-1.25-1.25-1.25h-8.5z" clip-rule="evenodd"/>
                                            </svg>
                                            {{ \Illuminate\Support\Str::limit($item->original_name ?? 'file', 24) }}
                                        </a>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- ============================================
             Footer — escape to dedicated workspace
             ============================================ --}}
        @if ($workspaceHref !== null)
            <div class="border-t border-slate-100 px-5 py-3 text-right">
                <a href="{{ $workspaceHref }}" wire:navigate
                    class="inline-flex min-h-[36px] items-center text-[11px] font-medium text-slate-500 hover:text-slate-800">
                    {{ $workspaceLabel }}
                </a>
            </div>
        @endif
    @endif
</div>
