<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * One OHLCV(+OI) bar. Prices are bcmath strings, matching the execution domain's
 * money handling (truncate, never round). Raw market data only — indicators are
 * derived by consumers, never stored on the candle (see marketdataarchitecture.md).
 */
final readonly class Candle
{
    public function __construct(
        public CarbonImmutable $timestamp,
        public string $open,
        public string $high,
        public string $low,
        public string $close,
        public ?string $volume = null,
        public ?string $openInterest = null,
    ) {}
}
