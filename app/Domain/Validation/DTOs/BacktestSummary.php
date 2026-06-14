<?php

namespace App\Domain\Validation\DTOs;

/**
 * Conventional headline metrics for the Strategy Lab Backtest workspace, **derived** from the
 * engine's existing per-trade outcomes (`TradeOutcome::returnPct`) and `SimulationReport` — not
 * new engine analytics. Win rate / profit factor / expectancy are aggregations of the per-trade
 * gross returns the BacktestEngine already produces; net return / max drawdown come straight
 * from the CapitalSimulator. Kept out of the engine DTOs on purpose (the engine stays
 * descriptive); this presentation-layer bundle is where the trader-facing summary lives.
 */
final readonly class BacktestSummary
{
    public function __construct(
        public int $tradeCount,
        public ?float $winRatePct,        // null when there are no trades
        public ?float $profitFactor,      // null when there are no losing trades (undefined)
        public float $expectancyPct,      // mean gross return per trade
        public float $netReturnPct,
        public float $netMaxDrawdownPct,
        public float $grossReturnPct,
    ) {}
}
