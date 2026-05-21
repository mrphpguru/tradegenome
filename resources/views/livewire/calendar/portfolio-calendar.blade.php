<div class="space-y-5">

    @php
        $tz = auth()->user()->timezone ?? config('app.timezone', 'UTC');
        $hasSelection = $selectedDate !== '';
        $tradingDayCount = collect($result->days)->filter(fn ($d) => $d->hasActivity())->count();
        $monthlyPnlValue = (float) $result->monthlyPnl;
        $monthlyGroupCount = collect($result->days)->sum(fn ($d) => $d->groupCount);
        $monthlyHasStructures = $result->monthlyExecutionCount > $monthlyGroupCount;
    @endphp

    {{-- ============================================
         Header — terse, calendar-first
         ============================================ --}}
    <header class="flex flex-wrap items-center gap-3">
        <div class="flex items-center gap-1">
            <button type="button" wire:click="previousMonth"
                class="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700" aria-label="Previous month">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                    <path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 010 1.06L9.06 10l3.73 3.71a.75.75 0 11-1.06 1.06l-4.25-4.24a.75.75 0 010-1.06l4.25-4.24a.75.75 0 011.06 0z" clip-rule="evenodd"/>
                </svg>
            </button>
            <h1 class="min-w-[170px] text-center text-lg font-semibold text-slate-900">{{ $monthLabel }}</h1>
            <button type="button" wire:click="nextMonth"
                class="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700" aria-label="Next month">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                    <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 010-1.06L10.94 10 7.21 6.29a.75.75 0 111.06-1.06l4.25 4.24a.75.75 0 010 1.06l-4.25 4.24a.75.75 0 01-1.06 0z" clip-rule="evenodd"/>
                </svg>
            </button>
        </div>

        <button type="button" wire:click="goToToday"
            class="rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
            Today
        </button>

        {{-- Strategy filter (CAL-1B) --}}
        <div class="relative">
            <select
                wire:model.live="selectedStrategyId"
                class="rounded-md border-slate-200 bg-white py-1.5 pl-3 pr-8 text-xs font-medium text-slate-700 shadow-none focus:border-primary-500 focus:ring-primary-500"
                aria-label="Filter by strategy"
            >
                <option value="">All strategies</option>
                @foreach ($strategies as $strategy)
                    <option value="{{ $strategy->id }}">{{ $strategy->name }}</option>
                @endforeach
            </select>
        </div>

        <div class="ml-auto flex items-center gap-3 text-xs">
            <span class="text-slate-500">Monthly</span>
            <span @class([
                'font-mono font-semibold tabular-nums',
                'text-emerald-700' => $monthlyPnlValue > 0,
                'text-rose-700' => $monthlyPnlValue < 0,
                'text-slate-700' => $monthlyPnlValue === 0.0,
            ])>
                {{ $monthlyPnlValue > 0 ? '+' : '' }}{{ number_format($monthlyPnlValue, 2) }}
            </span>
            <span class="text-slate-300">·</span>
            <span class="text-slate-600">{{ $tradingDayCount }} {{ $tradingDayCount === 1 ? 'day' : 'days' }}</span>
            <span class="text-slate-300">|</span>
            <span class="text-slate-600">{{ $monthlyGroupCount }} {{ $monthlyGroupCount === 1 ? 'trade' : 'trades' }}</span>
            @if ($monthlyHasStructures)
                <span class="text-slate-400">·</span>
                <span class="text-slate-500">{{ $result->monthlyExecutionCount }} legs</span>
            @endif
            @if ($result->hasAnyReviewGap)
                <span class="text-slate-300">·</span>
                <span class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">
                    <span class="inline-block h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                    review pending
                </span>
            @endif
        </div>
    </header>

    <div @class([
        'grid gap-6',
        'grid-cols-1' => ! $hasSelection,
        'grid-cols-1 lg:grid-cols-[1fr_360px]' => $hasSelection,
    ])>

        {{-- ============================================
             Calendar surface
             ============================================ --}}
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">

            {{-- Desktop: 7 day columns (flexible) + gap + 1 week-rail column --}}
            <div class="hidden lg:block">

                {{-- Weekday labels --}}
                <div class="mb-2 flex items-center">
                    <div class="grid flex-1 grid-cols-7 gap-2">
                        @foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $weekday)
                            <div class="px-1 text-center text-[11px] font-medium uppercase tracking-wide text-slate-500">{{ $weekday }}</div>
                        @endforeach
                    </div>
                    <div class="ml-4 w-32"></div>
                </div>

                {{-- Week rows --}}
                @foreach ($weeks as $weekIndex => $week)
                    @php
                        $weekPnl = (float) $week['pnl'];
                        $weekTradedDays = collect($week['days'])->filter(fn ($d) => $d->hasActivity())->count();
                    @endphp
                    <div class="mb-2 flex items-stretch last:mb-0">

                        {{-- 7 day cells --}}
                        <div class="grid flex-1 grid-cols-7 gap-2">
                            @foreach ($week['days'] as $day)
                                @php
                                    $date = \Carbon\CarbonImmutable::parse($day->date, $tz);
                                    $inFocusedMonth = $date->format('Y-m') === $focusedStart->format('Y-m');
                                    $isToday = $day->date === $today;
                                    $isFuture = $day->date > $today;
                                    $isSelected = $day->date === $selectedDate;
                                    $pnl = (float) $day->dayPnl;
                                    $traded = $inFocusedMonth && ! $isFuture && $day->hasActivity();

                                    $cellClasses = 'border-slate-200 bg-white';
                                    if ($traded && $pnl > 0) {
                                        $cellClasses = 'border-emerald-200 bg-emerald-50';
                                    } elseif ($traded && $pnl < 0) {
                                        $cellClasses = 'border-rose-200 bg-rose-50';
                                    } elseif ($traded) {
                                        $cellClasses = 'border-slate-200 bg-slate-50';
                                    }
                                @endphp

                                @if (! $inFocusedMonth)
                                    {{-- Off-month: blank placeholder, holds grid position --}}
                                    <div class="min-h-[92px]"></div>
                                @else
                                    <button
                                        type="button"
                                        wire:click="selectDay('{{ $day->date }}')"
                                        @class([
                                            'group relative flex min-h-[92px] flex-col rounded-lg border p-2 text-left transition',
                                            $cellClasses,
                                            'hover:border-slate-300' => ! $isSelected && ! $isToday,
                                            'ring-2 ring-primary-500 ring-offset-1' => $isToday && ! $isSelected,
                                            'ring-2 ring-primary-600 ring-offset-1' => $isSelected,
                                        ])
                                        aria-label="{{ $date->format('D, M j') }}{{ $day->hasActivity() ? ', ' . $day->executionCount . ' execution(s)' : '' }}"
                                    >
                                        {{-- Top row: icon (if traded) + date number --}}
                                        <div class="flex items-start justify-between">
                                            @if ($traded)
                                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 text-slate-400">
                                                    <path fill-rule="evenodd" d="M5.75 2a.75.75 0 0 1 .75.75V4h7V2.75a.75.75 0 0 1 1.5 0V4h.25A2.75 2.75 0 0 1 18 6.75v8.5A2.75 2.75 0 0 1 15.25 18H4.75A2.75 2.75 0 0 1 2 15.25v-8.5A2.75 2.75 0 0 1 4.75 4H5V2.75A.75.75 0 0 1 5.75 2zM3.5 8.5v6.75c0 .69.56 1.25 1.25 1.25h10.5c.69 0 1.25-.56 1.25-1.25V8.5h-13z" clip-rule="evenodd"/>
                                                </svg>
                                            @else
                                                <span></span>
                                            @endif
                                            <span @class([
                                                'text-xs tabular-nums',
                                                'font-semibold text-slate-900' => $traded || $isToday,
                                                'text-slate-500' => ! $traded && ! $isToday,
                                            ])>{{ str_pad((string) $date->day, 2, '0', STR_PAD_LEFT) }}</span>
                                        </div>

                                        {{-- Centered P&L + trade count (only on traded days) --}}
                                        @if ($traded)
                                            <div class="mt-auto flex flex-col items-center pb-0.5 leading-tight">
                                                <span @class([
                                                    'font-mono text-base font-bold tabular-nums',
                                                    'text-emerald-700' => $pnl > 0,
                                                    'text-rose-700' => $pnl < 0,
                                                    'text-slate-700' => $pnl === 0.0,
                                                ])>
                                                    {{ $pnl > 0 ? '+' : '' }}{{ $this->compactPnl($pnl) }}
                                                </span>
                                                <span class="mt-0.5 text-[10px] text-slate-500">
                                                    {{ $day->groupCount }} {{ $day->groupCount === 1 ? 'trade' : 'trades' }}@if ($day->hasMultiLegStructures()) · {{ $day->executionCount }} legs @endif
                                                </span>
                                            </div>
                                        @endif

                                        {{-- Review-gap dot --}}
                                        @if ($day->hasReviewGap)
                                            <span class="absolute right-1.5 top-1.5 inline-block h-1.5 w-1.5 rounded-full bg-amber-500" aria-label="review pending"></span>
                                        @endif
                                    </button>
                                @endif
                            @endforeach
                        </div>

                        {{-- Week-rail card --}}
                        <div class="ml-4 flex w-32 flex-col items-start justify-center rounded-lg border border-slate-100 bg-white px-3 py-2">
                            <span class="text-[11px] font-medium text-slate-500">Week {{ $weekIndex + 1 }}</span>
                            @if ($week['executionCount'] > 0)
                                <span @class([
                                    'mt-0.5 font-mono text-lg font-bold tabular-nums leading-tight',
                                    'text-emerald-700' => $weekPnl > 0,
                                    'text-rose-700' => $weekPnl < 0,
                                    'text-slate-700' => $weekPnl === 0.0,
                                ])>
                                    {{ $weekPnl > 0 ? '+' : '' }}{{ $this->compactPnl($weekPnl) }}
                                </span>
                                <span class="mt-1 inline-flex items-center rounded-full border border-slate-200 px-2 py-0.5 text-[10px] text-slate-600">
                                    {{ $weekTradedDays }} {{ $weekTradedDays === 1 ? 'day' : 'days' }}
                                </span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Mobile: vertical week stack --}}
            <div class="lg:hidden space-y-4">
                @foreach ($weeks as $weekIndex => $week)
                    @php
                        $weekHasFocused = collect($week['days'])->contains(fn ($d) => \Carbon\CarbonImmutable::parse($d->date, $tz)->format('Y-m') === $focusedStart->format('Y-m'));
                        $weekPnl = (float) $week['pnl'];
                        $weekTradedDays = collect($week['days'])->filter(fn ($d) => $d->hasActivity())->count();
                    @endphp
                    @if ($weekHasFocused)
                        <div>
                            <div class="mb-1.5 flex items-center justify-between">
                                <p class="text-xs font-semibold text-slate-700">Week {{ $weekIndex + 1 }}</p>
                                @if ($week['executionCount'] > 0)
                                    <p class="text-xs">
                                        <span @class([
                                            'font-mono font-bold tabular-nums',
                                            'text-emerald-700' => $weekPnl > 0,
                                            'text-rose-700' => $weekPnl < 0,
                                        ])>
                                            {{ $weekPnl > 0 ? '+' : '' }}{{ $this->compactPnl($weekPnl) }}
                                        </span>
                                        <span class="text-slate-500">· {{ $weekTradedDays }} {{ $weekTradedDays === 1 ? 'day' : 'days' }}</span>
                                    </p>
                                @endif
                            </div>
                            <div class="grid grid-cols-7 gap-1.5">
                                @foreach ($week['days'] as $day)
                                    @php
                                        $date = \Carbon\CarbonImmutable::parse($day->date, $tz);
                                        $inFocusedMonth = $date->format('Y-m') === $focusedStart->format('Y-m');
                                        $isToday = $day->date === $today;
                                        $isFuture = $day->date > $today;
                                        $isSelected = $day->date === $selectedDate;
                                        $pnl = (float) $day->dayPnl;
                                        $traded = $inFocusedMonth && ! $isFuture && $day->hasActivity();

                                        $cellClasses = 'border-slate-200 bg-white';
                                        if ($traded && $pnl > 0) {
                                            $cellClasses = 'border-emerald-200 bg-emerald-50';
                                        } elseif ($traded && $pnl < 0) {
                                            $cellClasses = 'border-rose-200 bg-rose-50';
                                        } elseif ($traded) {
                                            $cellClasses = 'border-slate-200 bg-slate-50';
                                        }
                                    @endphp
                                    @if (! $inFocusedMonth)
                                        <div class="min-h-[68px]"></div>
                                    @else
                                        <button
                                            type="button"
                                            wire:click="selectDay('{{ $day->date }}')"
                                            @class([
                                                'relative flex min-h-[68px] flex-col rounded-md border p-1.5 text-left',
                                                $cellClasses,
                                                'ring-2 ring-primary-500' => $isToday && ! $isSelected,
                                                'ring-2 ring-primary-600' => $isSelected,
                                            ])
                                        >
                                            <span @class([
                                                'text-[10px] tabular-nums',
                                                'font-semibold text-slate-900' => $traded || $isToday,
                                                'text-slate-500' => ! $traded && ! $isToday,
                                            ])>{{ $date->day }}</span>
                                            @if ($traded)
                                                <span @class([
                                                    'mt-auto font-mono text-[11px] font-bold tabular-nums',
                                                    'text-emerald-700' => $pnl > 0,
                                                    'text-rose-700' => $pnl < 0,
                                                ])>{{ $pnl > 0 ? '+' : '' }}{{ $this->compactPnl($pnl) }}</span>
                                            @endif
                                            @if ($day->hasReviewGap)
                                                <span class="absolute right-1 top-1 inline-block h-1.5 w-1.5 rounded-full bg-amber-500"></span>
                                            @endif
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </section>

        {{-- ============================================
             Day detail panel — only when a day is selected
             ============================================ --}}
        @if ($hasSelection)
            <aside class="lg:sticky lg:top-20 lg:h-fit">
                <livewire:calendar.day-detail-panel
                    :date="$selectedDate"
                    :strategy-id="$selectedStrategyId"
                    :key="'day-'.$selectedDate.'-'.($selectedStrategyId ?? 'all')"
                />
            </aside>
        @endif
    </div>
</div>
