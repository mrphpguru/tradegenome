<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use Carbon\CarbonImmutable;

/**
 * Constructs the AN-2 default baseline for a given execution:
 * "same strategy + same symbol, 90 days ending just before this
 * execution closed."
 *
 * Two important properties:
 *   1. The baseline excludes the execution itself by construction
 *      (period ends at execution.closed_at, exclusive). No need for a
 *      per-execution "exclude" filter on Scope.
 *   2. The label is the EXACT string that appears in card observations
 *      and the baseline subtitle. Renderers do not synthesize their own
 *      baseline labels.
 */
final class BaselineFactory
{
    public const BASELINE_DAYS = 90;

    /**
     * Build the (Period, Scope, Label) tuple for a given execution.
     * `sampleSize` is filled in by the caller after a query runs —
     * we don't run the query here because each builder may want different
     * sample-size semantics (e.g. cohort sub-totals vs total executions).
     */
    public function forExecution(StrategyExecution $execution, int $sampleSize): BaselineDescriptor
    {
        $end   = CarbonImmutable::instance($execution->closed_at);
        $start = $end->subDays(self::BASELINE_DAYS);

        $period = new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       'last '.self::BASELINE_DAYS.' days',
        );

        $scope = new Scope(
            userId:     $execution->user_id,
            strategyId: $execution->strategyVersion->strategy_id,
            symbol:     $execution->symbol,
        );

        return new BaselineDescriptor(
            label:      'same strategy & symbol, last '.self::BASELINE_DAYS.' days',
            period:     $period,
            scope:      $scope,
            sampleSize: $sampleSize,
        );
    }
}
