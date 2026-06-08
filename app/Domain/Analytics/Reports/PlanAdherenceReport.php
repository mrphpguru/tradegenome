<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\PlanAdherenceReportResult;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Enums\PlanAdherenceAnswer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Plan adherence + plan capture over a Period+Scope. Pure read over
 * `strategy_executions` and the current review version.
 *
 * Descriptive, non-causal, sample-size-aware. NEVER asserts causation
 * or judges the trader — the report supplies counts and ratios; copy
 * lives in the insight builder.
 */
final class PlanAdherenceReport
{
    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
    ) {
    }

    public function build(Period $period, Scope $scope): PlanAdherenceReportResult
    {
        $executions = $this->query->run($period, $scope);

        $closed = $executions->count();

        $reviewed = $executions->filter(
            fn (StrategyExecution $e) => $e->executionReview?->currentVersion !== null,
        )->values();
        $reviewedCount = $reviewed->count();

        $captured = $executions->filter(
            fn (StrategyExecution $e) => $e->planned_entry !== null && $e->planned_stop !== null,
        )->count();

        $followedYes = $reviewed->filter(
            fn (StrategyExecution $e) => $e->executionReview->currentVersion->followed_plan === PlanAdherenceAnswer::Yes,
        )->count();

        return new PlanAdherenceReportResult(
            period:               $period,
            scope:                $scope,
            dataAsOf:             $this->dataAsOfFor($executions),
            closedSampleSize:     $closed,
            reviewedSampleSize:   $reviewedCount,
            planCapturedCount:    $captured,
            followedPlanYesCount: $followedYes,
            planCapture:          $this->ratio($captured, $closed),
            subjectiveAdherence:  $this->ratio($followedYes, $reviewedCount),
        );
    }

    private function ratio(int $numerator, int $denominator): MetricValue
    {
        if ($denominator === 0) {
            return MetricValue::empty('pct');
        }

        return new MetricValue(
            value:      bcdiv((string) $numerator, (string) $denominator, 4),
            sampleSize: $denominator,
            unit:       'pct',
        );
    }

    /**
     * @param  Collection<int, StrategyExecution>  $executions
     */
    private function dataAsOfFor(Collection $executions): CarbonImmutable
    {
        $maxTs = $executions
            ->map(fn (StrategyExecution $e) => $e->updated_at?->getTimestamp() ?? 0)
            ->max() ?? 0;

        return CarbonImmutable::createFromTimestamp($maxTs ?: time());
    }
}
