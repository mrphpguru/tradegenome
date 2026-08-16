<?php

namespace App\Domain\MarketData\Chart\Contracts;

use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Context\InstrumentContext;

/**
 * The single seam a future chart overlay implements. An overlay reads its own engine (Price
 * Structure, Liquidity, Option Structure, …) scoped to the shared InstrumentContext and the visible
 * window, and returns drawing primitives — it never touches the chart JS, the base candle series,
 * or another overlay. Register an implementation in ChartOverlayRegistry and it renders; that is
 * the whole extension contract (see docs/architecture/CHART_ARCHITECTURE.md).
 *
 * NOTE: no implementations exist yet by design — Sprint 8 ships the empty registry. The eight named
 * overlays (Price Structure, Liquidity, Option Walls, Trade Markers, Replay, Journal, Risk, AI
 * annotations) each land as one class implementing this interface, in later sprints.
 */
interface ChartOverlayProvider
{
    /** Stable machine id, e.g. 'price-structure'. Also the layer-toggle key on the client. */
    public function key(): string;

    /** Human label for the layer toggle. */
    public function title(): string;

    /** Whether the layer is drawn by default when the chart first renders. */
    public function defaultVisible(): bool;

    /**
     * How often this overlay's data changes (Sprint 9). The live path recomputes only overlays whose
     * cadence a given tick could have changed — a `Static` layer is never re-run. Intrinsic to the
     * overlay type, not the emission.
     */
    public function cadence(): OverlayCadence;

    /**
     * What this overlay can participate in (Sprint 9): replay, interaction, live, export, mobile.
     * Declared once, read by the client and future chart modes so behaviour is data-driven rather
     * than hard-coded per layer.
     */
    public function capabilities(): OverlayCapabilities;

    /** Emit this overlay's primitives for the given context + visible window. */
    public function collect(InstrumentContext $context, ChartWindow $window): OverlaySet;
}
