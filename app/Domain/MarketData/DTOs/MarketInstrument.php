<?php

namespace App\Domain\MarketData\DTOs;

use App\Domain\Trades\Enums\Market;

/**
 * Broker-independent handle for the thing whose candles we want. Until the
 * MD-1 instrument master exists, an execution is identified by its symbol +
 * market; a provider resolves that to its own token. Carries an optional
 * instrumentMasterId for when MD-1 lands — callers should not depend on it yet.
 */
final readonly class MarketInstrument
{
    public function __construct(
        public string $symbol,
        public Market $market,
        public ?int $instrumentMasterId = null,
    ) {}
}
