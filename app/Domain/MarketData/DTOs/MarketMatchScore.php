<?php

namespace App\Domain\MarketData\DTOs;

/**
 * MK-1 Market Match — the trader's own historical outcomes for an instrument,
 * conditioned on today's market regime. Descriptive only: a 0–100 score derived from
 * the user's avg-R and win rate in this regime, plus the per-direction record. When
 * the sample is below `needed`, `score` is null and the surface shows the cold-start
 * copy ("building your profile") rather than a fabricated number.
 */
final readonly class MarketMatchScore
{
    /**
     * @param array<string, array{n: int, winRate: ?float, avgR: ?float}> $byDirection
     */
    public function __construct(
        public string $symbol,
        public ?string $regimeLabel,
        public int $sampleSize,
        public int $needed,
        public bool $sufficient,
        public ?int $score,
        public ?float $avgR,
        public ?float $winRate,
        public array $byDirection,
    ) {}

    public function isColdStart(): bool
    {
        return ! $this->sufficient;
    }
}
