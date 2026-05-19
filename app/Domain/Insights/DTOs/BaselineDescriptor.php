<?php

namespace App\Domain\Insights\DTOs;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;

/**
 * Describes the baseline cohort a card is comparing against.
 *
 * `label` is the human-readable string surfaced on the card itself
 * (e.g. "Same strategy + same symbol, last 90 days"). The Period and
 * Scope are kept for queryability and so consumers can re-run the same
 * baseline computation if needed.
 *
 * `sampleSize` is the cohort size that fed the comparison — surfaced
 * prominently in the card's "(90d, n=14)" parenthetical and used by
 * the InsightCard.sufficientSample check.
 */
final readonly class BaselineDescriptor
{
    public function __construct(
        public string $label,
        public Period $period,
        public Scope $scope,
        public int $sampleSize,
    ) {
    }
}
