<?php

namespace App\Domain\Validation\DTOs;

use Carbon\CarbonImmutable;

/**
 * Result of running the BacktestEngine over a completed-trade stream (Validation context,
 * Mode A): the per-trade `TradeOutcome`s plus descriptive distributions of the fields they
 * carry (return %, MFE %, MAE %, holding bars). These are summaries of the per-trade outputs,
 * NOT trading metrics — no profit factor, win rate, expectancy, or equity curve by design.
 */
final readonly class BacktestReport
{
    /** @param TradeOutcome[] $outcomes */
    public function __construct(
        public string $strategy,
        public string $instrument,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $granularity,
        public int $barsScanned,
        public int $tradeCount,
        public float $avgReturnPct,
        public float $minReturnPct,
        public float $maxReturnPct,
        public float $avgMfePct,
        public float $avgMaePct,
        public float $avgHoldingBars,
        public array $outcomes,
    ) {}
}
