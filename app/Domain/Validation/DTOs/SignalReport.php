<?php

namespace App\Domain\Validation\DTOs;

use Carbon\CarbonImmutable;

/**
 * Result of exploring a strategy's ENTRY signals over a window (Validation context, Phase
 * A2) — no trades, no PnL. Validates that the DSL + indicators produce a sane signal stream
 * before any trade simulation.
 */
final readonly class SignalReport
{
    /** @param CarbonImmutable[] $signalTimestamps */
    public function __construct(
        public string $strategy,
        public string $instrument,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $granularity,
        public int $barsScanned,
        public int $signalCount,
        public float $signalsPerMonth,
        public ?CarbonImmutable $firstSignal,
        public ?CarbonImmutable $lastSignal,
        public array $signalTimestamps,
    ) {}
}
