<?php

namespace App\Domain\MarketData\Chart\Overlays\Primitives;

/**
 * A price band, optionally bounded in time. The vocabulary for area-type overlays: liquidity
 * zones, fair-value gaps, order blocks, value areas. A null time bound means the band extends
 * across the whole visible range. Rendered by the JS as a shaded box primitive.
 */
final readonly class OverlayZone
{
    public function __construct(
        public float $priceHigh,
        public float $priceLow,
        public ?int $timeFrom = null,   // epoch seconds — null = from the left edge
        public ?int $timeTo = null,     // epoch seconds — null = to the right edge
        public ?string $color = null,
        public ?string $label = null,
    ) {}

    public function toArray(): array
    {
        return [
            'priceHigh' => $this->priceHigh,
            'priceLow' => $this->priceLow,
            'timeFrom' => $this->timeFrom,
            'timeTo' => $this->timeTo,
            'color' => $this->color,
            'label' => $this->label,
        ];
    }
}
