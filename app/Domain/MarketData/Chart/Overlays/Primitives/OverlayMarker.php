<?php

namespace App\Domain\MarketData\Chart\Overlays\Primitives;

/**
 * A point anchored to a bar (time) and optionally a price. The vocabulary for event-type overlays:
 * trade entry/exit markers, journal notes, replay steps, and AI annotations. Rendered by the JS as
 * a lightweight-charts series marker.
 */
final readonly class OverlayMarker
{
    /** @param array<string, mixed> $meta domain payload for interaction/tooltip — never for rendering */
    public function __construct(
        public int $time,                    // epoch seconds — the bar it attaches to
        public ?float $price = null,
        public string $position = 'aboveBar', // aboveBar | belowBar | inBar
        public string $shape = 'circle',      // circle | arrowUp | arrowDown | square
        public ?string $color = null,
        public ?string $text = null,
        public ?string $id = null,
        public array $meta = [],
    ) {}

    public function toArray(): array
    {
        return [
            'time' => $this->time,
            'price' => $this->price,
            'position' => $this->position,
            'shape' => $this->shape,
            'color' => $this->color,
            'text' => $this->text,
            'id' => $this->id,
            'meta' => $this->meta,
        ];
    }
}
