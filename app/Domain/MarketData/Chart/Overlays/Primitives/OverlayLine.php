<?php

namespace App\Domain\MarketData\Chart\Overlays\Primitives;

/**
 * A horizontal price line spanning the whole chart. The vocabulary for level-type overlays:
 * option walls (call/put wall at a strike), max pain, liquidity barriers, and risk levels
 * (stop / target). Rendered by the JS as a lightweight-charts price line.
 *
 * `id` + `meta` (Sprint 9) make a primitive addressable: `id` is stable within its layer so the
 * client can correlate a click/hover back to this exact line, and `meta` carries the domain payload
 * (e.g. the wall's OI and writer intent) an interaction or tooltip surfaces — without the renderer
 * needing to know what a "wall" is. Both are optional; a purely decorative line omits them.
 */
final readonly class OverlayLine
{
    /** @param array<string, mixed> $meta domain payload for interaction/tooltip — never for rendering */
    public function __construct(
        public float $price,
        public ?string $label = null,
        public ?string $color = null,
        public string $style = 'solid',   // solid | dashed | dotted
        public int $width = 1,
        public ?string $id = null,
        public array $meta = [],
    ) {}

    public function toArray(): array
    {
        return [
            'price' => $this->price,
            'label' => $this->label,
            'color' => $this->color,
            'style' => $this->style,
            'width' => $this->width,
            'id' => $this->id,
            'meta' => $this->meta,
        ];
    }
}
