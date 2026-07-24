<?php

namespace App\Domain\MarketData\Chart\Overlays;

use App\Domain\MarketData\Chart\Contracts\ChartPaneOverlayProvider;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;

/**
 * RESERVED CONCEPT (Sprint 9) — the return type of a future {@see ChartPaneOverlayProvider}.
 * NOT rendered, NOT wired into any registry, and deliberately minimal.
 *
 * A price overlay ({@see OverlaySet}) draws primitives ON the price pane. A pane overlay is the
 * sibling that owns its OWN sub-pane with its own series — the shape needed for an OI-by-strike
 * histogram, an IV pane, an RSI oscillator, or a cumulative-delta pane. None of those are expressible
 * as line/marker/zone/segment, which is exactly why the pane concept is a separate branch rather than
 * a fifth primitive. This class exists so the seam is named and typed before the feature is built;
 * the `series` shape is intentionally left as an opaque descriptor to be pinned down when the first
 * pane overlay is designed. See docs/architecture/CHART_ARCHITECTURE.md §"Pane overlays (reserved)".
 */
final readonly class PaneOverlaySet
{
    /**
     * @param  array<int, array<string, mixed>>  $series  reserved: sub-pane series descriptors (shape TBD)
     */
    public function __construct(
        public string $key,
        public string $title,
        public array $series = [],
        public OverlayCadence $cadence = OverlayCadence::PerBar,
        public bool $visible = true,
    ) {}

    public function isEmpty(): bool
    {
        return $this->series === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'kind' => 'pane',
            'series' => $this->series,
            'cadence' => $this->cadence->value,
            'visible' => $this->visible,
        ];
    }
}
