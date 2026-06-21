<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

/**
 * LE-1 · the nearest significant liquidity on one side of price (LE-1 §9). `reason` is
 * a one-line factual summary; `whySignificant` is the factual bullet list (zone type +
 * any confluence sources) the card surfaces. `distanceAtr` is the signed ATR distance
 * to price. A null `zone` is the honest "nothing significant this side" — the card
 * shows "—", never a fabricated level.
 *
 * @param array<int, string> $whySignificant
 */
final readonly class Barrier
{
    /** @param array<int, string> $whySignificant */
    public function __construct(
        public ?LiquidityZone $zone,
        public ?string $reason,
        public float $confidence,
        public ?float $distanceAtr,
        public array $whySignificant = [],
    ) {}

    public function hasZone(): bool
    {
        return $this->zone !== null;
    }

    /** No significant liquidity on this side. */
    public static function none(): self
    {
        return new self(zone: null, reason: null, confidence: 0.0, distanceAtr: null, whySignificant: []);
    }
}
