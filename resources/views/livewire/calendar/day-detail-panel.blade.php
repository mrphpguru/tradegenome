<div class="rounded-2xl border border-slate-200 bg-white shadow-sm">

    @if ($mode === 'group')

        {{-- ============================================
             Group / trade-idea detail (replaces panel content)
             ============================================ --}}
        <livewire:calendar.group-detail-view
            :cardKey="$cardKey"
            :date="$date"
            :key="'group-'.$cardKey.'-'.$date"
        />

    @else

        {{-- ============================================
             Day header
             ============================================ --}}
        <header class="flex items-start justify-between border-b border-slate-100 px-5 py-4">
            <div>
                <p class="text-[10px] uppercase tracking-wide text-slate-500">Day detail</p>
                <h2 class="mt-0.5 text-base font-semibold text-slate-900">{{ $dateLabel }}</h2>
                <p class="mt-1 text-xs text-slate-600">
                    {{ count($cards) }} {{ count($cards) === 1 ? 'trade' : 'trades' }}
                    @if (count($cards) > 0)
                        · net
                        <span class="font-mono font-semibold tabular-nums {{ $dayPnl >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                            {{ $dayPnl > 0 ? '+' : '' }}{{ number_format($dayPnl, 2) }}
                        </span>
                    @endif
                </p>
            </div>
            <button type="button" wire:click.prevent="$parent.closeDayDetail"
                class="rounded-md p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label="Close">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                    <path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd"/>
                </svg>
            </button>
        </header>

        {{-- ============================================
             Empty state
             ============================================ --}}
        @if (empty($cards))
            <div class="px-5 py-8 text-center text-sm text-slate-500">
                No closed trades on this day.
            </div>
        @else

            {{-- ============================================
                 Trade cards (one per trade idea)
                 ============================================ --}}
            <div class="divide-y divide-slate-100">
                @foreach ($cards as $card)
                    @php
                        $pnl = (float) $card->netPnl;
                        $cardKey = $card->isGroup() ? 'g:'.$card->executionGroupId : 'e:'.$card->legExecutionIds[0];
                        $openedLocal = $card->openedAt->setTimezone($timezone);
                        $closedLocal = $card->closedAt->setTimezone($timezone);
                    @endphp
                    <button
                        type="button"
                        wire:click="openCard('{{ $cardKey }}')"
                        class="block w-full px-5 py-3 text-left transition hover:bg-slate-50"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="flex min-w-0 gap-3">
                                {{-- Glyph --}}
                                <div class="mt-0.5 flex-shrink-0">
                                    @if ($card->glyph === 'group')
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400">
                                            <path fill-rule="evenodd" d="M5.75 2a.75.75 0 0 1 .75.75V4h7V2.75a.75.75 0 0 1 1.5 0V4h.25A2.75 2.75 0 0 1 18 6.75v8.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25v-8.5A2.75 2.75 0 0 1 4.75 4H5V2.75A.75.75 0 0 1 5.75 2zM3.5 8.5v6.75c0 .69.56 1.25 1.25 1.25h10.5c.69 0 1.25-.56 1.25-1.25V8.5h-13z" clip-rule="evenodd"/>
                                        </svg>
                                    @elseif ($card->glyph === 'long')
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-emerald-600">
                                            <path fill-rule="evenodd" d="M10 17a.75.75 0 0 1-.75-.75V5.612l-3.97 3.97a.75.75 0 1 1-1.06-1.06l5.25-5.25a.75.75 0 0 1 1.06 0l5.25 5.25a.75.75 0 1 1-1.06 1.06l-3.97-3.97V16.25A.75.75 0 0 1 10 17z" clip-rule="evenodd"/>
                                        </svg>
                                    @else
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-rose-600">
                                            <path fill-rule="evenodd" d="M10 3a.75.75 0 0 1 .75.75v10.638l3.97-3.97a.75.75 0 0 1 1.06 1.06l-5.25 5.25a.75.75 0 0 1-1.06 0l-5.25-5.25a.75.75 0 1 1 1.06-1.06l3.97 3.97V3.75A.75.75 0 0 1 10 3z" clip-rule="evenodd"/>
                                        </svg>
                                    @endif
                                </div>

                                {{-- Label + meta --}}
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-slate-900">{{ $card->label }}</p>
                                    <p class="mt-0.5 text-[11px] text-slate-500">
                                        {{ $card->legCount }} {{ $card->legCount === 1 ? 'leg' : 'legs' }}
                                        · opened {{ $openedLocal->format('H:i') }}
                                        · closed {{ $closedLocal->format('H:i') }}
                                    </p>
                                    @if (! $card->isFullyReviewed())
                                        <p class="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-amber-700">
                                            <span class="inline-block h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                                            @if ($card->unreviewedLegCount === $card->totalLegCount && $card->totalLegCount === 1)
                                                review pending
                                            @else
                                                {{ $card->unreviewedLegCount }} of {{ $card->totalLegCount }} legs need a review
                                            @endif
                                        </p>
                                    @endif
                                </div>
                            </div>

                            {{-- P&L + R --}}
                            <div class="flex-shrink-0 text-right">
                                <div @class([
                                    'font-mono text-sm font-bold tabular-nums',
                                    'text-emerald-700' => $pnl > 0,
                                    'text-rose-700' => $pnl < 0,
                                    'text-slate-700' => $pnl === 0.0,
                                ])>
                                    {{ $pnl > 0 ? '+' : '' }}{{ number_format($pnl, 2) }}
                                </div>
                                @if ($card->avgR !== null && $card->legCount > 1)
                                    <div class="text-[10px] text-slate-500 tabular-nums" title="Average R across {{ $card->legCount }} legs">
                                        {{ (float) $card->avgR >= 0 ? '+' : '' }}{{ $card->avgR }} R avg
                                    </div>
                                @elseif ($card->avgR !== null)
                                    <div class="text-[10px] text-slate-500 tabular-nums">{{ (float) $card->avgR >= 0 ? '+' : '' }}{{ $card->avgR }} R</div>
                                @endif
                            </div>
                        </div>
                    </button>
                @endforeach
            </div>
        @endif
    @endif
</div>
