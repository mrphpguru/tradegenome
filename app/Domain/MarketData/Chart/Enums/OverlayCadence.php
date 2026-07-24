<?php

namespace App\Domain\MarketData\Chart\Enums;

/**
 * How often an overlay's data changes — its intrinsic refresh rate, declared by each provider.
 *
 * The live path uses this to decide what to recompute on a tick: a `Static` overlay (trade markers,
 * journal notes) is drawn once and never touched again, while a `PerCapture` overlay (option walls)
 * is refreshed each new option-chain capture and `PerBar` (price structure) each new candle. Without
 * this, every open chart would re-run every overlay engine on every 15s poll — the N× redundancy the
 * Sprint 8 doc flagged. See docs/architecture/CHART_ARCHITECTURE.md §"Overlay cadence".
 */
enum OverlayCadence: string
{
    /** Never changes within a session once drawn (trade markers, journal, closed-trade replay). */
    case Static = 'static';

    /** Changes when a new candle prints (price structure, liquidity from candles). */
    case PerBar = 'per_bar';

    /** Changes when a new option-chain capture lands (option walls, max pain, PCR-derived). */
    case PerCapture = 'per_capture';

    /** Changes on every tick, faster than a bar (a future live-quote or streaming overlay). */
    case Live = 'live';
}
