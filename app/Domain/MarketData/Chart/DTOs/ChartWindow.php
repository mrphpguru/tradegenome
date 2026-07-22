<?php

namespace App\Domain\MarketData\Chart\DTOs;

use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * The slice of time the chart is showing: instrument, timeframe, and the [from, to] window the
 * candles were fetched for. Passed to every overlay provider so an overlay scopes its data to what
 * is actually on screen (e.g. only the swings within the visible range) rather than the whole
 * history. Overlays read the instrument/expiry/capture from the MarketContext, and the range here.
 */
final readonly class ChartWindow
{
    public function __construct(
        public string $instrument,
        public Timeframe $timeframe,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $maxBars,
    ) {}
}
