<?php

namespace App\Domain\MarketData\Chart\Overlays;

use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayLine;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayMarker;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlaySegment;
use App\Domain\MarketData\Chart\Overlays\Primitives\OverlayZone;

/**
 * One overlay's contribution to the chart: a named, toggleable layer built from the four drawing
 * primitives. A `ChartOverlayProvider` returns one of these; the JS renders each primitive kind
 * with the matching lightweight-charts call and groups them under `key` for the layer toggle.
 *
 * This is the whole surface a future overlay implements against — it never touches the chart JS or
 * the base candle series, only emits primitives. That is the extension seam for Sprint 9+.
 */
final class OverlaySet
{
    /**
     * @param  array<int, OverlayLine>  $lines
     * @param  array<int, OverlayMarker>  $markers
     * @param  array<int, OverlayZone>  $zones
     * @param  array<int, OverlaySegment>  $segments
     */
    public function __construct(
        public readonly string $key,      // stable id, e.g. 'price-structure'
        public readonly string $title,    // human label for the layer toggle
        public readonly bool $visible = true,
        public array $lines = [],
        public array $markers = [],
        public array $zones = [],
        public array $segments = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->lines === [] && $this->markers === [] && $this->zones === [] && $this->segments === [];
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'visible' => $this->visible,
            'lines' => array_map(fn (OverlayLine $l) => $l->toArray(), $this->lines),
            'markers' => array_map(fn (OverlayMarker $m) => $m->toArray(), $this->markers),
            'zones' => array_map(fn (OverlayZone $z) => $z->toArray(), $this->zones),
            'segments' => array_map(fn (OverlaySegment $s) => $s->toArray(), $this->segments),
        ];
    }
}
