<?php

namespace App\Domain\MarketData\Chart\DTOs;

use App\Domain\MarketData\Chart\Enums\ChartMode;
use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * The slice of time the chart is showing: instrument, timeframe, and the [from, to] window the
 * candles were fetched for. Passed to every overlay provider so an overlay scopes its data to what
 * is actually on screen (e.g. only the swings within the visible range) rather than the whole
 * history. Overlays read the instrument/expiry/capture from the MarketContext, and the range here.
 *
 * `mode` (Sprint 9, reserved) names how the window was produced. Today it is always
 * {@see ChartMode::Live}; when replay lands, the read model builds the window with `to = playhead T`
 * and `mode = Replay`, and overlays that declare `supportsReplay` re-derive as of `to`. It rides on
 * the window because a mode's whole job is to control this range — see the CHART_ARCHITECTURE doc.
 */
final readonly class ChartWindow
{
    public function __construct(
        public string $instrument,
        public Timeframe $timeframe,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $maxBars,
        public ChartMode $mode = ChartMode::Live,
    ) {}
}
