<?php

namespace App\Domain\MarketData\Liquidity\Builders;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityMap;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;

/**
 * LE-1B · the CURATED Liquidity Map — a trader should read the landscape in seconds, so
 * the map surfaces at most five zones around price:
 *
 *   Major Above · Nearest Above · (Current Price) · Nearest Below · Major Below
 *   + optionally the single Most Recent Sweep
 *
 * NOT the ~200 swept rows the raw zone list contains. Major and Nearest are distinct
 * (Major is the strongest zone on a side *excluding* the nearest). "Swept" is collapsed
 * to one entry — the most recently taken level — for context, not a flood. Deterministic;
 * no trade ranking. (The Current Price marker is inserted by the presenter from
 * LiquidityResult.currentPrice.)
 */
final class LiquidityMapBuilder
{
    public function build(array $zones, float $currentPrice): LiquidityMap
    {
        $live = array_values(array_filter($zones, static fn (LiquidityZone $z) => ! $z->isConsumed()));

        $above = $this->side($live, $currentPrice, true);   // sorted nearest→farthest
        $below = $this->side($live, $currentPrice, false);

        $nearestAbove = $above[0] ?? null;
        $nearestBelow = $below[0] ?? null;

        $majorAbove = $this->strongestExcept($above, $nearestAbove);
        $majorBelow = $this->strongestExcept($below, $nearestBelow);

        $recentSweep = $this->mostRecentSweep($zones);

        $picked = [];
        if ($majorAbove !== null) {
            $picked[] = $majorAbove->with(role: ZoneRole::Major);
        }
        if ($nearestAbove !== null) {
            $picked[] = $nearestAbove->with(role: ZoneRole::Nearest);
        }
        if ($nearestBelow !== null) {
            $picked[] = $nearestBelow->with(role: ZoneRole::Nearest);
        }
        if ($majorBelow !== null) {
            $picked[] = $majorBelow->with(role: ZoneRole::Major);
        }
        if ($recentSweep !== null) {
            $picked[] = $recentSweep->with(role: ZoneRole::Swept);
        }

        usort($picked, static fn (LiquidityZone $a, LiquidityZone $b) => $b->price <=> $a->price);

        return new LiquidityMap($picked);
    }

    /**
     * Live zones on one side of price, nearest first.
     *
     * @param array<int, LiquidityZone> $live
     * @return array<int, LiquidityZone>
     */
    private function side(array $live, float $currentPrice, bool $above): array
    {
        $side = array_values(array_filter(
            $live,
            static fn (LiquidityZone $z) => $above ? $z->price > $currentPrice : $z->price < $currentPrice,
        ));
        usort($side, static fn (LiquidityZone $a, LiquidityZone $b) => abs($a->price - $currentPrice) <=> abs($b->price - $currentPrice));

        return $side;
    }

    /**
     * Strongest zone on a side, excluding the nearest (so Major != Nearest).
     *
     * @param array<int, LiquidityZone> $side
     */
    private function strongestExcept(array $side, ?LiquidityZone $exclude): ?LiquidityZone
    {
        $pool = array_values(array_filter($side, static fn (LiquidityZone $z) => $exclude === null || $z->id !== $exclude->id));
        if ($pool === []) {
            return null;
        }
        usort($pool, static fn (LiquidityZone $a, LiquidityZone $b) => [$b->strength, $b->price] <=> [$a->strength, $a->price]);

        return $pool[0];
    }

    /**
     * The single most recently swept (Consumed) zone, by last-changed time.
     *
     * @param array<int, LiquidityZone> $zones
     */
    private function mostRecentSweep(array $zones): ?LiquidityZone
    {
        $swept = array_values(array_filter($zones, static fn (LiquidityZone $z) => $z->isConsumed()));
        if ($swept === []) {
            return null;
        }
        usort($swept, static function (LiquidityZone $a, LiquidityZone $b) {
            return ($b->lastChangedAt?->getTimestamp() ?? 0) <=> ($a->lastChangedAt?->getTimestamp() ?? 0);
        });

        return $swept[0];
    }
}
