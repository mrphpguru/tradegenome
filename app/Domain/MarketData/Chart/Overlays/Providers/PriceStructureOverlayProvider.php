<?php

namespace App\Domain\MarketData\Chart\Overlays\Providers;

use App\Domain\MarketData\Chart\Contracts\ChartOverlayProvider;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayMarker;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlaySegment;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayZone;
use App\Domain\MarketData\Context\InstrumentContext;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;

/**
 * Price Structure overlay — the chart half of the Price Structure card. Its job (per
 * CHART_VISUALIZATION_SPEC): the chart must tell the SAME story as the card, so that if the card
 * disappeared the trader could still read the structure from the chart alone. Every field the card's
 * Structure + Price Position sections name has a drawn equivalent here:
 *
 *   Price Position → nearest OPEN **Demand** band (support) + nearest OPEN **Supply** band (resistance)
 *   Structure      → latest **Swing** marker · latest **BOS** break line · latest **CHoCH** break line
 *
 * It draws the single latest of each — exactly what the card shows — so it stays calm (no history,
 * no other zones; that archive is Stage B). And it reads the SAME facts the card names, via
 * {@see PriceStructureReadModel::nearestZoneGeometry()} + {@see PriceStructureReadModel::structureGeometry()},
 * so chart and card never drift. Colour follows the closed role palette: green = demand/bullish,
 * red = supply/bearish, gray = neutral reference (swing). BOS is a solid ray (confirmed continuation),
 * CHoCH a dashed ray (change of character). A timeframe with no facts yields an honest empty set.
 */
final class PriceStructureOverlayProvider implements ChartOverlayProvider
{
    /** Closed role palette — demand is support (green fill), supply is resistance (red fill). */
    private const DEMAND_COLOR = 'rgba(34,197,94,0.16)';

    private const SUPPLY_COLOR = 'rgba(239,68,68,0.16)';

    /** Structure break-line strokes (direction-tinted, matching the palette). */
    private const BULLISH_LINE = '#16a34a';

    private const BEARISH_LINE = '#dc2626';

    private const NEUTRAL_LINE = '#94a3b8';

    public function __construct(
        private readonly PriceStructureReadModel $structure,
    ) {}

    public function key(): string
    {
        return 'price-structure';
    }

    public function title(): string
    {
        return 'Price Structure';
    }

    public function defaultVisible(): bool
    {
        return true;
    }

    /** Structure re-derives as candles print. */
    public function cadence(): OverlayCadence
    {
        return OverlayCadence::PerBar;
    }

    public function capabilities(): OverlayCapabilities
    {
        return new OverlayCapabilities(
            supportsReplay: false,
            supportsInteraction: true,  // each shape carries type + direction in meta (Stage B hover)
            supportsLive: true,
            supportsExport: true,
            supportsMobile: true,
        );
    }

    public function collect(InstrumentContext $context, ChartWindow $window): OverlaySet
    {
        $symbol = $context->instrument;
        $tf = $window->timeframe->value;

        // Price Position → the two bracketing bands.
        $picked = $this->structure->nearestZoneGeometry($symbol, $tf);
        $zones = [];
        if ($picked['demand'] !== null) {
            $zones[] = $this->band($picked['demand'], 'demand', self::DEMAND_COLOR);
        }
        if ($picked['supply'] !== null) {
            $zones[] = $this->band($picked['supply'], 'supply', self::SUPPLY_COLOR);
        }

        // Structure section → the latest swing (marker) + latest BOS / CHoCH (break lines).
        $struct = $this->structure->structureGeometry($symbol, $tf);
        $rightEdge = $window->to->getTimestamp();

        $markers = [];
        if ($struct['swing'] !== null) {
            $markers[] = $this->swingMarker($struct['swing']);
        }

        $segments = [];
        if ($struct['bos'] !== null) {
            $segments[] = $this->breakLine($struct['bos'], 'BOS', 'solid', $rightEdge);
        }
        if ($struct['choch'] !== null) {
            $segments[] = $this->breakLine($struct['choch'], 'CHoCH', 'dashed', $rightEdge);
        }

        return $zones === [] && $markers === [] && $segments === []
            ? new OverlaySet($this->key(), $this->title(), $this->defaultVisible())
            : new OverlaySet($this->key(), $this->title(), $this->defaultVisible(), markers: $markers, zones: $zones, segments: $segments);
    }

    /**
     * A full-width horizontal band at the zone's price range — a support/resistance level the eye reads
     * as the bracket, not a time-boxed event. timeFrom/timeTo null = span the whole visible width.
     *
     * @param  array{priceHigh: float, priceLow: float, timeFrom: int, type: string, direction: string}  $g
     */
    private function band(array $g, string $side, string $color): OverlayZone
    {
        return new OverlayZone(
            priceHigh: $g['priceHigh'],
            priceLow: $g['priceLow'],
            timeFrom: null,
            timeTo: null,
            color: $color,
            label: ucfirst($side),   // 'Demand' | 'Supply'
            id: $side,
            meta: ['kind' => $g['type'], 'direction' => $g['direction']],
        );
    }

    /**
     * The latest swing as a bar marker — a High prints an arrow above the bar, a Low below — so the
     * trader sees the reference pivot the structure reads from.
     *
     * @param  array{price: float, time: int, kind: string}  $g
     */
    private function swingMarker(array $g): OverlayMarker
    {
        $isHigh = $g['kind'] === 'High';

        return new OverlayMarker(
            time: $g['time'],
            price: $g['price'],
            position: $isHigh ? 'aboveBar' : 'belowBar',
            shape: $isHigh ? 'arrowDown' : 'arrowUp',
            color: self::NEUTRAL_LINE,
            text: 'Swing '.$g['kind'],
            id: 'swing',
            meta: ['price' => $g['price']],
        );
    }

    /**
     * A BOS / CHoCH as a horizontal ray from the break bar to the right edge, at the level that broke —
     * direction-tinted, labelled, so the chart shows where structure last shifted (and which way).
     *
     * @param  array{level: float, time: int, direction: string}  $g
     */
    private function breakLine(array $g, string $label, string $style, int $rightEdge): OverlaySegment
    {
        $color = match ($g['direction']) {
            'bullish' => self::BULLISH_LINE,
            'bearish' => self::BEARISH_LINE,
            default => self::NEUTRAL_LINE,
        };

        return new OverlaySegment(
            time1: $g['time'],
            price1: $g['level'],
            time2: $rightEdge,
            price2: $g['level'],
            color: $color,
            style: $style,
            label: $label,
            id: strtolower($label),
            meta: ['direction' => $g['direction']],
        );
    }
}
