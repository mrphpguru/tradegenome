<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Plan-adherence baseline factory. 30-day rolling window — reviewed
 * trades accumulate slower than the form actions that feed the 7-day
 * workflow-rhythm cards, so the adherence surface needs more room.
 *
 * Scope is user-only because adherence is a property of the trader's
 * planning + reflection workflow, not of a single strategy or symbol.
 */
final class PlanAdherenceBaselineFactory
{
    public const BASELINE_DAYS = 30;

    public function forUser(User $user, int $sampleSize): BaselineDescriptor
    {
        $end   = CarbonImmutable::now();
        $start = $end->subDays(self::BASELINE_DAYS);

        $period = new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       'last '.self::BASELINE_DAYS.' days',
        );

        $scope = new Scope(userId: $user->id);

        return new BaselineDescriptor(
            label:      'last '.self::BASELINE_DAYS.' days',
            period:     $period,
            scope:      $scope,
            sampleSize: $sampleSize,
        );
    }
}
