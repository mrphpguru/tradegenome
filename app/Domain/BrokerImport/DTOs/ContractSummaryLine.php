<?php

namespace App\Domain\BrokerImport\DTOs;

use App\Domain\Execution\Enums\LegSide;

/**
 * One row of the note's "Derivative Segment Summary" — the broker's own
 * per-contract aggregate. Used to cross-check the fill-level
 * aggregation (docs/IMP-2 §6, "summary cross-check"), not to import.
 *
 * `broughtForward` marks B/F or C/F open positions (quantity only, no
 * WAP); these are not closed trades. For traded lines, `side` + `wap`
 * give the broker's buy or sell weighted-average for the contract.
 */
final readonly class ContractSummaryLine
{
    public function __construct(
        public string $instrument,   // normalized, exchange suffix stripped
        public string $exchange,
        public ?LegSide $side,       // null when broughtForward
        public int $quantity,
        public ?string $wap,         // weighted-average price (Rs), null when broughtForward
        public bool $broughtForward,
    ) {
    }
}
