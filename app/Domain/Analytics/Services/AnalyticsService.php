<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Analytics\DTOs\CalendarDayTradeCard;
use App\Domain\Analytics\DTOs\CalendarMonthResult;
use App\Domain\Analytics\DTOs\CognitionMismatchReportResult;
use App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult;
use App\Domain\Analytics\DTOs\InstrumentOutcomesResult;
use App\Domain\Analytics\DTOs\OutcomeBaselineResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\PlanAdherenceReportResult;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SetupOutcomesResult;
use App\Domain\Analytics\Queries\TradeCardsForDay;
use App\Domain\Analytics\DTOs\SignalCorrelationReportResult;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportResult;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportResult;
use App\Domain\Analytics\Reports\CognitionMismatchReport;
use App\Domain\Analytics\Reports\ExecutionBehaviorReport;
use App\Domain\Analytics\Reports\InstrumentOutcomesReport;
use App\Domain\Analytics\Reports\OutcomeBaselineReport;
use App\Domain\Analytics\Reports\PlanAdherenceReport;
use App\Domain\Analytics\Reports\PortfolioCalendarReport;
use App\Domain\Analytics\Reports\SetupOutcomesReport;
use App\Domain\Analytics\Reports\SignalCorrelationReport;
use App\Domain\Analytics\Reports\StrategyEvolutionReport;
use App\Domain\Analytics\Reports\WorkflowFrictionReport;

/**
 * Single public entry point for the analytics layer.
 *
 * The facade is intentionally thin — it dispatches to one report per
 * method and adds no logic of its own. CLI commands, Livewire components,
 * and any future caller speak only to this class. They do NOT reach into
 * Reports/, Queries/, Metrics/ directly.
 *
 * Keeping this boundary narrow makes the analytics layer cheap to wrap
 * (e.g. with caching, audit logging, or rate limiting) in later phases
 * without touching every consumer.
 */
final class AnalyticsService
{
    public function __construct(
        private readonly ExecutionBehaviorReport $behavior,
        private readonly SignalCorrelationReport $signalCorrelation,
        private readonly CognitionMismatchReport $cognitionMismatch,
        private readonly StrategyEvolutionReport $strategyEvolution,
        private readonly WorkflowFrictionReport $workflowFriction,
        private readonly OutcomeBaselineReport $outcomeBaseline,
        private readonly PortfolioCalendarReport $portfolioCalendar,
        private readonly TradeCardsForDay $tradeCardsForDay,
        private readonly PlanAdherenceReport $planAdherence,
        private readonly InstrumentOutcomesReport $instrumentOutcomes,
        private readonly SetupOutcomesReport $setupOutcomes,
    ) {
    }

    public function executionBehavior(Period $period, Scope $scope): ExecutionBehaviorReportResult
    {
        return $this->behavior->build($period, $scope);
    }

    public function signalCorrelation(Period $period, Scope $scope): SignalCorrelationReportResult
    {
        return $this->signalCorrelation->build($period, $scope);
    }

    public function cognitionMismatch(Period $period, Scope $scope): CognitionMismatchReportResult
    {
        return $this->cognitionMismatch->build($period, $scope);
    }

    public function strategyEvolution(Period $period, Scope $scope): StrategyEvolutionReportResult
    {
        return $this->strategyEvolution->build($period, $scope);
    }

    public function workflowFriction(Period $period, Scope $scope): WorkflowFrictionReportResult
    {
        return $this->workflowFriction->build($period, $scope);
    }

    /**
     * Focused outcome-metric snapshot for a Scope+Period. One-sided
     * (no cohort split). Used by the AN-2 Insights layer's baseline
     * comparisons.
     */
    public function outcomeBaseline(Period $period, Scope $scope): OutcomeBaselineResult
    {
        return $this->outcomeBaseline->build($period, $scope);
    }

    /**
     * Per-trading-day rollup of closed executions for a Scope+Period
     * (typically a month). Drives the CAL-1A Portfolio Calendar.
     *
     * Trading-day = DATE(closed_at) in the user's timezone.
     */
    public function portfolioCalendarMonth(Period $period, Scope $scope, string $timezone): CalendarMonthResult
    {
        return $this->portfolioCalendar->build($period, $scope, $timezone);
    }

    /**
     * Per-trade-idea cards for a single trading day. Groups closed
     * executions by `execution_group_id`; standalones become their
     * own card. Drives the CAL-1A v2 day detail panel.
     *
     * @return array<int, CalendarDayTradeCard>
     */
    public function tradeCardsForDay(string $tradingDate, Scope $scope, string $timezone): array
    {
        return $this->tradeCardsForDay->run($tradingDate, $scope, $timezone);
    }

    /**
     * Plan-discipline pulse — share of closed trades that had a written
     * plan, and (for reviewed trades) share where the trader marked
     * plan adherence as 'yes'. Powers the AN-2 Plan Adherence card.
     */
    public function planAdherence(Period $period, Scope $scope): PlanAdherenceReportResult
    {
        return $this->planAdherence->build($period, $scope);
    }

    /**
     * Closed-execution outcomes for one instrument over a period, as lightweight rows
     * carrying each trade's stored market_regime. Powers MK-1's regime-conditioned
     * Market Match (MarketMatchService buckets the rows by the current regime).
     */
    public function instrumentOutcomes(Period $period, Scope $scope): InstrumentOutcomesResult
    {
        return $this->instrumentOutcomes->build($period, $scope);
    }

    /**
     * Real closed trades split by the setup the trader tagged, the funding wallet, both, or the symbol
     * (66_TRADE_SETUP_TAG.md). Optional filters narrow to one setup ('untagged' for none) or one wallet.
     */
    public function setupOutcomes(Period $period, Scope $scope, string $by = 'setup', ?string $setup = null, ?string $wallet = null,
        ?string $source = null): SetupOutcomesResult
    {
        return $this->setupOutcomes->build($period, $scope, $by, $setup, $wallet, $source);
    }
}
