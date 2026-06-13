<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;

/**
 * The atomic unit the metrics calculator consumes (Validation context): one resolved
 * outcome, mode-agnostic. Both a Mode-A trade and a Mode-B scored call reduce to this.
 * Carries return in BOTH bases (rMultiple / pct); the chosen MetricBasis selects which.
 */
final readonly class TradeResult
{
    public function __construct(
        public Direction $direction,
        public Outcome $outcome,
        public Regime $regime,
        public ?float $rMultiple = null,
        public ?float $pct = null,
        public ?int $holdingBars = null,
    ) {}
}
