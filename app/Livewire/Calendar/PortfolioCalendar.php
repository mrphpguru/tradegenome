<?php

namespace App\Livewire\Calendar;

use App\Domain\Analytics\DTOs\CalendarDay;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Phase CAL-1A: Portfolio Calendar.
 *
 * Trader-facing operational surface. Cells are derive-on-read from
 * existing analytics data; clicking a cell opens DayDetailPanel for
 * drill-down. AnalyticsService::portfolioCalendarMonth is the only
 * data entry point.
 *
 * See docs/CAL-1A_PORTFOLIO_CALENDAR.md for the canonical spec.
 */
#[Layout('layouts.app')]
#[Title('Portfolio Calendar')]
class PortfolioCalendar extends Component
{
    /** Y-m, deep-linkable. */
    #[Url(as: 'm', except: '')]
    public string $focusedMonth = '';

    /** Y-m-d of the cell the trader has selected, if any. */
    #[Url(as: 'd', except: '')]
    public string $selectedDate = '';

    /** Strategy filter (CAL-1B). Null = all strategies. */
    #[Url(as: 's', except: null)]
    public ?int $selectedStrategyId = null;

    public function mount(): void
    {
        if ($this->focusedMonth === '') {
            $this->focusedMonth = $this->resolveDefaultFocusedMonth()->format('Y-m');
        }
    }

    public function previousMonth(): void
    {
        $this->focusedMonth = $this->focusedMonthStart()->subMonth()->format('Y-m');
        $this->selectedDate = '';
    }

    public function nextMonth(): void
    {
        $this->focusedMonth = $this->focusedMonthStart()->addMonth()->format('Y-m');
        $this->selectedDate = '';
    }

    public function goToToday(): void
    {
        $this->focusedMonth = CarbonImmutable::now($this->timezone())->format('Y-m');
        $this->selectedDate = CarbonImmutable::now($this->timezone())->format('Y-m-d');
    }

    public function selectDay(string $date): void
    {
        // Cells outside the focused month are not selectable in CAL-1A.
        $focused = $this->focusedMonthStart();
        $candidate = CarbonImmutable::parse($date, $this->timezone());
        if ($candidate->format('Y-m') !== $focused->format('Y-m')) {
            return;
        }
        $this->selectedDate = $candidate->format('Y-m-d');
    }

    public function closeDayDetail(): void
    {
        $this->selectedDate = '';
    }

    /**
     * Hook fired by Livewire when the strategy picker changes.
     * Clear the selected day — the previously-selected day may no
     * longer have activity under the new scope.
     */
    public function updatedSelectedStrategyId(): void
    {
        $this->selectedDate = '';
    }

    public function render()
    {
        $timezone = $this->timezone();
        $focusedStart = $this->focusedMonthStart();
        $monthEnd = $focusedStart->addMonth();

        $period = new Period(
            start:       $focusedStart,
            end:         $monthEnd,
            granularity: PeriodGranularity::Month,
            label:       $focusedStart->format('F Y'),
        );

        $scope = $this->buildScope();

        $result = app(AnalyticsService::class)->portfolioCalendarMonth(
            $period,
            $scope,
            $timezone,
        );

        $report = app(\App\Domain\Analytics\Reports\PortfolioCalendarReport::class);
        $weeks = $report->weeklyProjection($result, $timezone);

        $today = CarbonImmutable::now($timezone)->format('Y-m-d');

        return view('livewire.calendar.portfolio-calendar', [
            'result'           => $result,
            'weeks'            => $weeks,
            'focusedStart'     => $focusedStart,
            'today'            => $today,
            'previousLabel'    => $focusedStart->subMonth()->format('M Y'),
            'nextLabel'        => $focusedStart->addMonth()->format('M Y'),
            'monthLabel'       => $focusedStart->format('F Y'),
            'strategies'       => $this->loadStrategies(),
            'selectedStrategy' => $this->selectedStrategyId
                ? Strategy::where('user_id', auth()->id())->find($this->selectedStrategyId)
                : null,
        ]);
    }

    private function buildScope(): Scope
    {
        return new Scope(
            userId:     auth()->id(),
            strategyId: $this->selectedStrategyId,
        );
    }

    /**
     * @return \Illuminate\Support\Collection<int, Strategy>
     */
    private function loadStrategies()
    {
        return Strategy::query()
            ->where('user_id', auth()->id())
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Compact, locale-agnostic P&L formatter for cells. 12345 → "12.3k".
     * Used by both the desktop and mobile renderings.
     */
    public function compactPnl(float $value): string
    {
        $abs = abs($value);
        if ($abs >= 100_000) {
            return number_format($abs / 100_000, 1).'L';
        }
        if ($abs >= 1_000) {
            return number_format($abs / 1_000, 1).'k';
        }
        return number_format($abs, 0);
    }

    private function focusedMonthStart(): CarbonImmutable
    {
        $tz = $this->timezone();
        return CarbonImmutable::createFromFormat('Y-m', $this->focusedMonth, $tz)
            ->startOfMonth();
    }

    private function timezone(): string
    {
        return auth()->user()->timezone ?? config('app.timezone', 'UTC');
    }

    /**
     * Last calendar month (within a bounded 6-month lookback) that
     * contains any closed execution for the current user. Falls back
     * to the current month.
     */
    private function resolveDefaultFocusedMonth(): CarbonImmutable
    {
        $tz = $this->timezone();
        $current = CarbonImmutable::now($tz)->startOfMonth();

        $lookbackStart = $current->subMonths(6);
        $latest = StrategyExecution::query()
            ->where('user_id', auth()->id())
            ->where('status', ExecutionStatus::Closed->value)
            ->where('closed_at', '>=', $lookbackStart->utc())
            ->orderByDesc('closed_at')
            ->value('closed_at');

        if ($latest === null) {
            return $current;
        }

        return CarbonImmutable::parse($latest, 'UTC')
            ->setTimezone($tz)
            ->startOfMonth();
    }
}
