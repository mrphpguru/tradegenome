<?php

namespace App\Domain\Dataset\DTOs;

use Carbon\CarbonImmutable;

/**
 * A single OHLCV(+OI) bar (Dataset Explorer context) — the canonical read shape for
 * `candle` and `future` datasets. Timestamps are UTC (storage-native); volume/oi are
 * nullable because not every source supplies them.
 */
final readonly class Bar
{
    public function __construct(
        public CarbonImmutable $ts,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public ?float $volume = null,
        public ?float $oi = null,
    ) {}
}
