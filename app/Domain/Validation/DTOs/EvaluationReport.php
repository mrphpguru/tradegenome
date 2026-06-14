<?php

namespace App\Domain\Validation\DTOs;

use Carbon\CarbonImmutable;

/**
 * Result of running the StrategyEvaluator over a candle window (Validation context, Mode A):
 * the completed-trade stream plus holding-period statistics. `entryCount` counts positions
 * opened; `exitCount` (= count of `trades`) counts those that closed — they differ by one
 * when a position is still open at the end of the window. No PnL by design.
 */
final readonly class EvaluationReport
{
    /** @param TradeEvent[] $trades */
    public function __construct(
        public string $strategy,
        public string $instrument,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $granularity,
        public int $barsScanned,
        public int $entryCount,
        public int $exitCount,
        public float $avgHoldingBars,
        public int $minHoldingBars,
        public int $maxHoldingBars,
        public array $trades,
        public ?OpenPosition $openPosition = null,
    ) {}

    /** A position opened but never closed within the window. */
    public function hasOpenPosition(): bool
    {
        return $this->entryCount > $this->exitCount;
    }
}
