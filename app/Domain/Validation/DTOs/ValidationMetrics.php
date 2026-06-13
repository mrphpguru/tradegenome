<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\ConfidenceTier;
use App\Domain\Validation\Enums\MetricBasis;

/**
 * The headline performance numbers for a strategy/influencer or a regime slice (Validation
 * context) — win rate, expectancy, profit factor, etc. A pure carrier; the values are
 * produced by the metrics calculator (a later phase). Rate/ratio fields are nullable when
 * there isn't enough data, and `basis` labels whether returns are R-multiples or percent.
 */
final readonly class ValidationMetrics
{
    public function __construct(
        public int $trades,
        public int $sample,
        public ConfidenceTier $confidence,
        public MetricBasis $basis,
        public ?float $winRate = null,
        public ?float $expectancy = null,
        public ?float $profitFactor = null,
        public ?float $avgWin = null,
        public ?float $avgLoss = null,
        public ?float $maxDrawdown = null,
        public ?float $avgHoldingBars = null,
    ) {}
}
