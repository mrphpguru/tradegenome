<?php

namespace App\Domain\MarketData\DTOs;

/**
 * The CE + PE greeks for one strike of a capture. Either side may be null when its leg was
 * not quoted or its IV is unsolvable, mirroring how option_chain_strikes stores nullable LTPs.
 */
final readonly class StrikeGreeks
{
    public function __construct(
        public float $strike,
        public ?OptionGreeks $ce,
        public ?OptionGreeks $pe,
    ) {}
}
