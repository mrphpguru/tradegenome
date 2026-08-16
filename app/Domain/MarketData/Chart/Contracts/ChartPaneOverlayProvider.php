<?php

namespace App\Domain\MarketData\Chart\Contracts;

use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Overlays\ChartOverlayRegistry;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\PaneOverlaySet;
use App\Domain\MarketData\Context\InstrumentContext;

/**
 * RESERVED SIBLING (Sprint 9) — the pane-overlay counterpart to {@see ChartOverlayProvider}.
 * NO implementations exist, and it is NOT wired into {@see ChartOverlayRegistry}
 * (that registry holds price overlays only). It is defined now so the extension point is a real,
 * typed seam before the first pane overlay (IV pane, OI-by-strike histogram, RSI, cumulative delta)
 * is built — the architecture reserves the branch rather than forcing those into the four price
 * primitives they cannot express.
 *
 * When the feature lands it gets its own registry and its own render branch on the client; a pane
 * overlay never draws on the price pane. See docs/architecture/CHART_ARCHITECTURE.md §"Pane overlays
 * (reserved)". Until then this interface is a placeholder contract with no runtime behaviour.
 */
interface ChartPaneOverlayProvider
{
    /** Stable machine id + toggle key, e.g. 'oi-histogram'. */
    public function key(): string;

    /** Human label for the pane. */
    public function title(): string;

    /** What this pane overlay can participate in (replay, interaction, live, export, mobile). */
    public function capabilities(): OverlayCapabilities;

    /** Emit the sub-pane's series for the given context + window. Reserved — unimplemented. */
    public function collect(InstrumentContext $context, ChartWindow $window): PaneOverlaySet;
}
