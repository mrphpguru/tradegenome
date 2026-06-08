<?php

namespace App\Domain\BrokerImport\DTOs;

use App\Domain\Execution\Enums\LegSide;
use Carbon\CarbonImmutable;

/**
 * One fill parsed from a contract note's trade table — a single
 * buy/sell of one instrument at one price and time. Raw and
 * pre-aggregation: the `instrument` is the contract description string
 * exactly as printed; symbol decomposition and grouping into
 * per-instrument legs happen later in the FillAggregator (step 3).
 */
final readonly class ContractNoteFill
{
    public function __construct(
        public string $instrument,
        public string $exchange,   // 'NSE' | 'MCX' | 'BSE' — from the fill's exchange prefix
        public LegSide $side,
        public int $quantity,
        public string $price,
        public ?CarbonImmutable $tradeTime,
        public ?string $orderNo,
        public ?string $tradeNo,
    ) {
    }
}
