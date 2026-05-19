<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Workflow-rhythm baseline factory. Short rolling window (7 days)
 * because operational rhythm changes quickly — week-over-week is the
 * natural cadence for "how am I working" awareness.
 *
 * Scope is user-only because workflow events aren't strategy/symbol-
 * specific (the trader's reflection cadence is a property of THEM, not
 * a property of one strategy).
 */
final class WorkflowBaselineFactory
{
    public const BASELINE_DAYS = 7;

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
