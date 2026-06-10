<?php

namespace App\Domain\MarketData\Bhavcopy;

/**
 * One normalized contract row parsed from an exchange EOD bhavcopy — either an
 * option (strike + CE/PE) or a future (strike/optionType null). Exchange-agnostic;
 * the per-exchange parsers map their columns onto this shape.
 */
final readonly class BhavcopyRow
{
    public function __construct(
        public string $underlying,   // TckrSymb / Symbol, e.g. NIFTY
        public string $kind,         // 'option' | 'future'
        public string $expiry,       // Y-m-d
        public ?float $strike,       // null for futures
        public ?string $optionType,  // CE | PE | null
        public ?float $close,
        public int $oi,
        public int $volume,
    ) {}

    public function isOption(): bool
    {
        return $this->kind === 'option';
    }
}
