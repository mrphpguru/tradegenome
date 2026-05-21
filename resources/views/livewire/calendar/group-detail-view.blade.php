<div>

    {{-- ============================================
         Header — label, back-link, totals
         ============================================ --}}
    <header class="flex items-start justify-between border-b border-slate-100 px-5 py-4">
        <div class="min-w-0">
            <button type="button" wire:click.prevent="$parent.closeCard"
                class="mb-1 inline-flex items-center gap-1 text-[11px] font-medium text-slate-500 hover:text-slate-800">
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
             Timeline strip
             ============================================ --}}
        @if (! empty($timelineEvents))
            <div class="border-b border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">Timeline</p>
                <ol class="space-y-1.5">
                    @foreach ($timelineEvents as $event)
                        @php
                            $leg = $event['leg'];
                            $exec = $event['execution'];
                            $whenLocal = $event['when']->setTimezone($timezone);
                            $sideValue = $leg->side?->value ?? '';
                            $kindValue = $leg->kind?->value ?? '';
                        @endphp
                        <li class="flex items-center gap-3 text-[11px]">
                            <span class="w-10 font-mono text-slate-500 tabular-nums">{{ $whenLocal->format('H:i') }}</span>
                            <span @class([
                                'inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide',
                                'bg-emerald-100 text-emerald-700' => $sideValue === 'buy',
                                'bg-rose-100 text-rose-700' => $sideValue === 'sell',
                                'bg-slate-100 text-slate-700' => ! in_array($sideValue, ['buy', 'sell'], true),
                            ])>{{ $sideValue }} {{ $kindValue }}</span>
                            <span class="truncate text-slate-700">{{ $exec->symbol }}</span>
                            <span class="ml-auto font-mono text-slate-500 tabular-nums">
                                {{ number_format((float) $leg->quantity, 0) }} @ {{ number_format((float) $leg->price, 2) }}
                            </span>
                        </li>
                    @endforeach
                </ol>
            </div>
        @endif

        {{-- ============================================
             Legs section (per-leg accordion)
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
                        class="block w-full text-left">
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
                            <div class="flex flex-wrap gap-2 text-[11px]">
                                @if ($hasReview)
                                    <a href="{{ route('executions.review', ['execution' => $exec->id]) }}"
                                        wire:navigate
                                        class="text-slate-600 hover:text-slate-900">view review →</a>
                                @else
                                    <a href="{{ route('executions.review', ['execution' => $exec->id]) }}"
                                        wire:navigate
                                        class="font-semibold text-amber-700 hover:text-amber-800">open review →</a>
                                @endif
                                <a href="{{ route('executions.show', ['execution' => $exec->id]) }}"
                                    wire:navigate
                                    class="text-slate-600 hover:text-slate-900">leg workspace →</a>
                            </div>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- ============================================
             Behavioral signals rollup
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
             Journal entries
             ============================================ --}}
        @if ($journals->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                    Journal · {{ $journals->count() }} {{ $journals->count() === 1 ? 'entry' : 'entries' }}
                </p>
                <ul class="space-y-2">
                    @foreach ($journals as $entry)
                        @php
                            $preview = trim((string) ($entry->execution_notes ?? $entry->lessons ?? ''));
                            if ($preview === '') { continue; }
                            $preview = mb_strimwidth($preview, 0, 120, '…');
                            $whenLocal = \Carbon\CarbonImmutable::parse($entry->created_at, 'UTC')->setTimezone($timezone);
                        @endphp
                        <li class="text-xs text-slate-600">
                            <span class="text-slate-400">{{ $whenLocal->format('M j · H:i') }} ·</span>
                            {{ $preview }}
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- ============================================
             Evidence
             ============================================ --}}
        @if ($evidence->isNotEmpty())
            <div class="border-t border-slate-100 px-5 py-3">
                <p class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                    Evidence · {{ $evidence->count() }}
                </p>
                <div class="flex flex-wrap gap-2">
                    @foreach ($evidence as $item)
                        <a href="{{ route('evidence.file', ['evidence' => $item->id]) }}"
                            target="_blank" rel="noopener"
                            class="inline-flex items-center gap-1 rounded border border-slate-200 px-2 py-1 text-[11px] text-slate-600 hover:bg-slate-50">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3 text-slate-400">
                                <path fill-rule="evenodd" d="M3 6.75A2.75 2.75 0 015.75 4h8.5A2.75 2.75 0 0117 6.75v6.5A2.75 2.75 0 0114.25 16h-8.5A2.75 2.75 0 013 13.25v-6.5zM5.75 5.5c-.69 0-1.25.56-1.25 1.25v6.5c0 .69.56 1.25 1.25 1.25h8.5c.69 0 1.25-.56 1.25-1.25v-6.5c0-.69-.56-1.25-1.25-1.25h-8.5zM7 9a1 1 0 100-2 1 1 0 000 2zm6 0l-2.5 3.5L9 11l-3 4h8L13 9z" clip-rule="evenodd"/>
                            </svg>
                            {{ \Illuminate\Support\Str::limit($item->original_name ?? 'screenshot', 24) }}
                        </a>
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
                    class="text-[11px] font-medium text-slate-500 hover:text-slate-800">
                    {{ $workspaceLabel }}
                </a>
            </div>
        @endif
    @endif
</div>
