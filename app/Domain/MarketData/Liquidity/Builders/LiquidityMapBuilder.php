<?php

namespace App\Domain\MarketData\Liquidity\Builders;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityMap;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;

/**
 * LE-1A Step 6 · groups scored zones into the Liquidity Map: Major (the strongest
 * structurally), Nearest (the first live zone above and below price), and Swept (zones
 * whose freshness is Consumed). Major and Nearest are mutually exclusive sets. Latent
 * zones (live, neither nearest nor among the strongest) are NOT surfaced — they remain
 * internal for the future Liquidity Radar. Deterministic; no trade ranking.
 */
final class LiquidityMapBuilder
{
    private const MAJOR_COUNT = 3;

    /**
     * @param array<int, LiquidityZone> $zones
     */
    public function build(array $zones, float $currentPrice): LiquidityMap
    {
        $swept = array_values(array_filter($zones, static fn (LiquidityZone $z) => $z->isConsumed()));
        $live = array_values(array_filter($zones, static fn (LiquidityZone $z) => ! $z->isConsumed()));

        $nearestAbove = $this->nearest($live, $currentPrice, true);
        $nearestBelow = $this->nearest($live, $currentPrice, false);
        $nearest = array_values(array_filter([$nearestAbove, $nearestBelow]));
        $nearestIds = array_map(static fn (LiquidityZone $z) => $z->id, $nearest);

        // Major = strongest live zones that are not the nearest ones (Major != Nearest).
        $majorPool = array_values(array_filter($live, static fn (LiquidityZone $z) => ! in_array($z->id, $nearestIds, true)));
        usort($majorPool, static fn (LiquidityZone $a, LiquidityZone $b) => [$b->strength, $b->price] <=> [$a->strength, $a->price]);
        $major = array_slice($majorPool, 0, self::MAJOR_COUNT);

        $tagged = [
            ...array_map(static fn (LiquidityZone $z) => $z->with(role: ZoneRole::Swept), $swept),
            ...array_map(static fn (LiquidityZone $z) => $z->with(role: ZoneRole::Nearest), $nearest),
            ...array_map(static fn (LiquidityZone $z) => $z->with(role: ZoneRole::Major), $major),
        ];

        usort($tagged, static fn (LiquidityZone $a, LiquidityZone $b) => $b->price <=> $a->price);

        return new LiquidityMap($tagged);
    }

    /**
     * @param array<int, LiquidityZone> $live
     */
    private function nearest(array $live, float $currentPrice, bool $above): ?LiquidityZone
    {
        $side = array_values(array_filter(
            $live,
            static fn (LiquidityZone $z) => $above ? $z->price > $currentPrice : $z->price < $currentPrice,
        ));

        if ($side === []) {
            return null;
        }

        usort($side, static fn (LiquidityZone $a, LiquidityZone $b) => abs($a->price - $currentPrice) <=> abs($b->price - $currentPrice));

        return $side[0];
    }
}
