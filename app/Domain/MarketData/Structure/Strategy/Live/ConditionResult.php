<?php

namespace App\Domain\MarketData\Structure\Strategy\Live;

/**
 * One condition of a live strategy evaluation: its label, which engine answers it, and whether it
 * currently holds — met / unmet / nodata (no-data is distinct from not-met so a missing feed is honest).
 */
final readonly class ConditionResult
{
    public function __construct(
        public string $label,
        public string $engine,   // price | option
        public string $status,   // met | unmet | nodata
        public string $detail = '',    // the observed evidence line ("Trend is down · need up")
        public ?float $distance = null, // magnitude to the trigger when meaningful (drives "→ N to go")
    ) {}
}
