<?php

namespace App\Domain\MarketData\Chart\Overlays\Primitives;

/**
 * A line between two (time, price) points. The vocabulary for structural-connection overlays:
 * BOS / CHoCH break lines, swing-to-swing connectors, trendlines. Rendered by the JS as a
 * two-point line primitive.
 */
final readonly class OverlaySegment
{
    /** @param array<string, mixed> $meta domain payload for interaction/tooltip — never for rendering */
    public function __construct(
        public int $time1,      // epoch seconds
        public float $price1,
        public int $time2,      // epoch seconds
        public float $price2,
        public ?string $color = null,
        public string $style = 'solid',   // solid | dashed | dotted
        public ?string $label = null,
        public ?string $id = null,
        public array $meta = [],
    ) {}

    public function toArray(): array
    {
        return [
            'time1' => $this->time1,
            'price1' => $this->price1,
            'time2' => $this->time2,
            'price2' => $this->price2,
            'color' => $this->color,
            'style' => $this->style,
            'label' => $this->label,
            'id' => $this->id,
            'meta' => $this->meta,
        ];
    }
}
