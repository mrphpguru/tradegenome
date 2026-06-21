<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Liquidity\Enums\ZoneRole;

/**
 * LE-1 · the ranked liquidity ladder for Card 1 (Major / Nearest / Swept) and the
 * future Liquidity Radar (Latent). Ordered by price (desc) so it renders straight into
 * the cockpit ladder.
 *
 * @param array<int, LiquidityZone> $zones
 */
final readonly class LiquidityMap
{
    /** @param array<int, LiquidityZone> $zones */
    public function __construct(
        public array $zones,
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @return array<int, LiquidityZone>
     */
    public function byRole(ZoneRole $role): array
    {
        return array_values(array_filter($this->zones, static fn (LiquidityZone $z) => $z->role === $role));
    }
}
