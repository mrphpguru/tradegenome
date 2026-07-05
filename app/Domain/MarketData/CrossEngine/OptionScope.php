<?php

namespace App\Domain\MarketData\CrossEngine;

/**
 * The option side of a cross-engine strategy's scope — which option series/cadence its Option.*
 * conditions read, alongside the price symbol/timeframe (docs/option-structure-engine/04).
 */
final readonly class OptionScope
{
    public function __construct(
        public string $underlying,
        public ?string $series,
        public string $cadence,
    ) {}
}
