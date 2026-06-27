<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Regime;

/**
 * One entry-regime cohort of a backtest's per-trade gross returns (Validation context, Mode A —
 * Phase 3A §2.5 PF-by-regime). A descriptive split, not a ranking: the regime the trades entered
 * in, the cohort size (always shown), and the conventional figures derived from the same per-trade
 * returns BacktestSummary uses. The split — "trend pays, range doesn't" — is the point; the
 * sample size gates how much it means.
 */
final readonly class RegimePerformance
{
    public function __construct(
        public Regime $regime,
        public int $tradeCount,
        public ?float $winRatePct,    // null when the cohort is empty (won't occur — rows have ≥1 trade)
        public ?float $profitFactor,  // null when the cohort has no losing trades (undefined)
        public float $expectancyPct,  // mean gross return per trade in the cohort
    ) {}
}
