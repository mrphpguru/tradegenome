<?php

namespace App\Domain\MarketData\Chart\Overlays\Providers;

use App\Domain\MarketData\Chart\Contracts\ChartOverlayProvider;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\OverlayCapabilities;
use App\Domain\MarketData\Chart\Overlays\OverlaySet;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayZone;
use App\Domain\MarketData\Context\MarketContext;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;

/**
 * Price Structure overlay — CHART_VISUALIZATION_SPEC Stage A ("the calm default"). It draws exactly
 * the two zones the 3-second read needs: the nearest OPEN **Demand** band (support) and nearest OPEN
 * **Supply** band (resistance) — and nothing else. No other zones, no BOS/CHoCH segments, no history:
 * those are the archive (Stage B).
 *
 * Crucially it reads the SAME selection the Price Structure card names, via
 * {@see PriceStructureReadModel::nearestZoneGeometry()} — so the zone drawn on the chart IS the zone
 * in the card (the spec's chart⇄card parity, §7). Colour follows the closed role palette (§5):
 * green = demand/support, red = supply/resistance, regardless of FVG vs order block. It scopes to the
 * page timeframe; a timeframe with no structure facts (e.g. 5m) yields an honest empty set.
 */
final class PriceStructureOverlayProvider implements ChartOverlayProvider
{
    /** Closed role palette (§5) — demand is support (green), supply is resistance (red). */
    private const DEMAND_COLOR = 'rgba(34,197,94,0.16)';

    private const SUPPLY_COLOR = 'rgba(239,68,68,0.16)';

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
            supportsInteraction: true,  // each band carries type + direction in meta (Stage B hover)
            supportsLive: true,
            supportsExport: true,
            supportsMobile: true,
        );
    }

    public function collect(MarketContext $context, ChartWindow $window): OverlaySet
    {
        $empty = new OverlaySet($this->key(), $this->title(), $this->defaultVisible());

        $picked = $this->structure->nearestZoneGeometry($context->instrument, $window->timeframe->value);

        $zones = [];
        if ($picked['demand'] !== null) {
            $zones[] = $this->band($picked['demand'], 'demand', self::DEMAND_COLOR);
        }
        if ($picked['supply'] !== null) {
            $zones[] = $this->band($picked['supply'], 'supply', self::SUPPLY_COLOR);
        }

        return $zones === []
            ? $empty
            : new OverlaySet($this->key(), $this->title(), $this->defaultVisible(), zones: $zones);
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
}
