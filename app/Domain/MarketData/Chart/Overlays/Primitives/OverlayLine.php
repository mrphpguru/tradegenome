<?php

namespace App\Domain\MarketData\Chart\Overlays\Primitives;

/**
 * A horizontal price line spanning the whole chart. The vocabulary for level-type overlays:
 * option walls (call/put wall at a strike), max pain, liquidity barriers, and risk levels
 * (stop / target). Rendered by the JS as a lightweight-charts price line.
 */
final readonly class OverlayLine
{
    public function __construct(
        public float $price,
        public ?string $label = null,
        public ?string $color = null,
        public string $style = 'solid',   // solid | dashed | dotted
        public int $width = 1,
    ) {}

    public function toArray(): array
    {
        return [
            'price' => $this->price,
            'label' => $this->label,
            'color' => $this->color,
            'style' => $this->style,
            'width' => $this->width,
        ];
    }
}
