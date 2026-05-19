<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Strategy\Models\Strategy;
use Carbon\CarbonImmutable;

/**
 * Strategy-level baseline factory. Wider window than the per-execution
 * BaselineFactory (365 days vs 90) because evolution analytics need to
 * span multiple versions, and version lifetimes are typically months.
 *
 * Scope filters by user + strategy — NOT by symbol — because the
 * trader cares about cross-symbol strategy behavior at this layer.
 */
final class StrategyBaselineFactory
{
    public const BASELINE_DAYS = 365;

    public function forStrategy(Strategy $strategy, int $sampleSize): BaselineDescriptor
    {
        $end   = CarbonImmutable::now();
        $start = $end->subDays(self::BASELINE_DAYS);

        $period = new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       'last '.self::BASELINE_DAYS.' days',
        );

        $scope = new Scope(
            userId:     $strategy->user_id,
            strategyId: $strategy->id,
        );

        return new BaselineDescriptor(
            label:      'this strategy, last '.self::BASELINE_DAYS.' days',
            period:     $period,
            scope:      $scope,
            sampleSize: $sampleSize,
        );
    }
}
