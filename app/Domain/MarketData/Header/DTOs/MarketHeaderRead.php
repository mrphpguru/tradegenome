<?php

namespace App\Domain\MarketData\Header\DTOs;

use Carbon\CarbonImmutable;

/**
 * Section 1 · Header read — identifies the market and its live price. Price and freshness come from
 * the every-minute option-chain capture (the freshest warehouse source; candles lag up to ~5 min),
 * scoped to the shared Market Context so the header names the same contract as the cards below it.
 */
final readonly class MarketHeaderRead
{
    public function __construct(
        public string $symbol,
        public ?float $price,        // front-month future reference, the freshest captured price
        public ?float $change,       // vs the session's opening capture
        public ?float $pctChange,
        public ?string $exchange,    // NSE | BSE | MCX
        public ?string $expiryLabel, // e.g. "28 Jul" — the context expiry the price belongs to
        public ?CarbonImmutable $asOf,
        public bool $marketOpen,
        public bool $isLive,         // market open AND the last capture is recent
        public bool $hasData,
    ) {}

    public static function empty(string $symbol): self
    {
        return new self($symbol, null, null, null, null, null, null, false, false, false);
    }
}
