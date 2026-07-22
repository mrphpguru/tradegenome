<?php

namespace App\Domain\MarketData\Chart\Contracts;

use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Context\MarketContext;

/**
 * The single seam a future chart overlay implements. An overlay reads its own engine (Price
 * Structure, Liquidity, Option Structure, …) scoped to the shared MarketContext and the visible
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

    /** Emit this overlay's primitives for the given context + visible window. */
    public function collect(MarketContext $context, ChartWindow $window): OverlaySet;
}
