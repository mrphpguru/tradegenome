<?php

namespace App\Domain\BrokerImport\DTOs;

/**
 * Output of FillAggregator: closed per-instrument positions ready for
 * composition (one NormalizedRow each), plus any carry-forward positions
 * that did not close within the note.
 */
final readonly class FillAggregationResult
{
    /**
     * @param  list<NormalizedRow>          $rows          closed positions
     * @param  list<CarryForwardPosition>   $carryForward  unclosed positions (notice only)
     * @param  list<string>                 $crossCheck    discrepancies vs the broker's printed summary
     */
    public function __construct(
        public array $rows,
        public array $carryForward,
        public array $crossCheck = [],
    ) {
    }
}
