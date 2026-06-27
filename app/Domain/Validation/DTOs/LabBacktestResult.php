<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Position\PositionPlan;

/**
 * Everything the Strategy Lab Backtest workspace renders for one run: the raw engine reports
 * (for the trade table + capital curves) plus the derived headline summary. When the strategy
 * carries a PositionPlan, the per-trade lot legs are included so the workspace can show the
 * partial/runner breakdown. Presentation bundle only.
 */
final readonly class LabBacktestResult
{
    /**
     * @param array<int, \App\Domain\Validation\Position\PositionLeg[]> $legsByTrade
     * @param RegimePerformance[] $regimeBreakdown PF/win-rate per entry-regime cohort (Phase 3A §2.5)
     */
    public function __construct(
        public BacktestReport $report,
        public SimulationReport $simulation,
        public BacktestSummary $summary,
        public ?PositionPlan $positionPlan = null,
        public array $legsByTrade = [],
        public array $regimeBreakdown = [],
    ) {}
}
