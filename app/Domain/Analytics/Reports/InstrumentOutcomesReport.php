<?php

namespace App\Domain\Analytics\Reports;

use App\Domain\Analytics\DTOs\InstrumentOutcomeRow;
use App\Domain\Analytics\DTOs\InstrumentOutcomesResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;

/**
 * Reduces a Scope+Period of closed executions to InstrumentOutcomeRow DTOs for the
 * MK-1 Market Match. Reuses ClosedExecutionsInPeriod (user-scoped, closed_at-anchored,
 * symbol-filterable via Scope). Computes win/loss with the same bcmath semantics as
 * the WinRate metric so the two never disagree.
 */
final class InstrumentOutcomesReport
{
    public function __construct(
        private readonly ClosedExecutionsInPeriod $query,
    ) {}

    public function build(Period $period, Scope $scope): InstrumentOutcomesResult
    {
        $rows = $this->query->run($period, $scope)
            ->map(function (StrategyExecution $e) {
                $pnl = (string) ($e->realized_pnl ?? '0');
                $cmp = bccomp($pnl, '0', 8);

                return new InstrumentOutcomeRow(
                    closedAt:     CarbonImmutable::parse($e->closed_at),
                    marketRegime: $e->market_regime,
                    direction:    $e->direction,
                    realizedR:    $e->realized_r !== null ? (string) $e->realized_r : null,
                    realizedPnl:  $pnl,
                    isWin:        $cmp > 0,
                    isLoss:       $cmp < 0,
                );
            })
            ->all();

        return new InstrumentOutcomesResult($period, $scope, $rows);
    }
}
