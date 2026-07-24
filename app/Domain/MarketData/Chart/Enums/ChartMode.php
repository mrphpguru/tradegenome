<?php

namespace App\Domain\MarketData\Chart\Enums;

/**
 * How the chart is being driven for one render. RESERVED CONCEPT (Sprint 9) — only `Live` is used
 * today; `Replay` and `Historical` are named now so the seam exists before the feature does.
 *
 * A mode is NOT an overlay. Overlays are pure functions of (context, window) drawn *on top of* the
 * candles; a mode controls the candles themselves — which time window is fetched and, for `Replay`,
 * a playhead that advances `to` over time. Because the mode sits upstream of overlays (it decides
 * the ChartWindow), replay could never be a ChartOverlayProvider; it is this. See
 * docs/architecture/CHART_ARCHITECTURE.md §"Chart Mode".
 */
enum ChartMode: string
{
    /** The default: live tail updates, window ends at "now". */
    case Live = 'live';

    /** Reserved — window ends at a playhead T that advances; overlays render "as of" T. Not built. */
    case Replay = 'replay';

    /** Reserved — a fixed historical window with no live tail (e.g. a shared/exported view). Not built. */
    case Historical = 'historical';
}
