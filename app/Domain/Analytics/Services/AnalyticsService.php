<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Analytics\DTOs\CognitionMismatchReportResult;
use App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult;
use App\Domain\Analytics\DTOs\OutcomeBaselineResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SignalCorrelationReportResult;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportResult;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportResult;
use App\Domain\Analytics\Reports\CognitionMismatchReport;
use App\Domain\Analytics\Reports\ExecutionBehaviorReport;
use App\Domain\Analytics\Reports\OutcomeBaselineReport;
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
}
