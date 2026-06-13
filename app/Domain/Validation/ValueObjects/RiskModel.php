<?php

namespace App\Domain\Validation\ValueObjects;

/**
 * The risk parameters of a strategy ruleset (Validation context): position size in R,
 * reward:risk target, and a max holding period in bars. All optional for a draft.
 */
final readonly class RiskModel
{
    public function __construct(
        public ?float $sizeR = null,
        public ?float $rr = null,
        public ?int $maxBars = null,
    ) {}
}
