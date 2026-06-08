<?php

namespace App\Domain\MarketData\DTOs;

/**
 * A live/last-traded quote for one instrument, source-agnostic. Numbers are floats
 * (display values, not money math) — this is real-time market state, not an
 * execution outcome. `instrumentId` ties it back to the instrument master row.
 */
final readonly class MarketQuote
{
    public function __construct(
        public ?int $instrumentId,
        public string $symbol,
        public string $exchange,
        public string $token,
        public float $ltp,
        public float $change,
        public float $pctChange,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public float $volume,
        public float $oi,
        public ?string $updatedAt,
    ) {}
}
