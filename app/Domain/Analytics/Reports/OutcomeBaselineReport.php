<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\OutcomeBaselineResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Metrics\AverageHoldDuration;
use App\Domain\Analytics\Metrics\AverageR;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\MedianHoldDuration;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Focused outcome-metric snapshot for a Scope+Period. The Insights
 * layer's baseline-comparison cards (AN-2) consume this via
 * AnalyticsService::outcomeBaseline().
 *
 * Returns a flat OutcomeBaselineResult — not a multi-row report —
 * because Insight cards need a small, fixed set of outcome numbers
 * without cohort splitting. Adding more cohort-style splits here would
 * duplicate SignalCorrelationReport / CognitionMismatchReport.
 *
 * Descriptive, one-sided. No interpretation.
 */
final class OutcomeBaselineReport
{
    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
    ) {
    }

    public function build(Period $period, Scope $scope): OutcomeBaselineResult
    {
        $executions = $this->query->run($period, $scope);

        return new OutcomeBaselineResult(
            period:             $period,
            scope:              $scope,
            dataAsOf:           $this->dataAsOfFor($executions),
            sampleSize:         $executions->count(),
            expectancy:         (new Expectancy)->calculate($executions),
            winRate:            (new WinRate)->calculate($executions),
            averageR:           (new AverageR)->calculate($executions),
            averageHoldMinutes: (new AverageHoldDuration)->calculate($executions),
            medianHoldMinutes:  (new MedianHoldDuration)->calculate($executions),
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
