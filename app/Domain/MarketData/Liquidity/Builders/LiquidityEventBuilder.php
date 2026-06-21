<?php

namespace App\Domain\MarketData\Liquidity\Builders;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityEvent;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;
use App\Domain\MarketData\Liquidity\Support\LiquidityLabels;

/**
 * LE-1A Step 6 · the "Next Thing To Watch" — a single factual statement of price's
 * CURRENT relationship to the nearest/most-relevant liquidity, chosen by ATR-distance
 * bands plus freshness. Factual and descriptive only: it reports what IS (testing,
 * approaching, between, swept, vacuum) — never a directional opinion or trade advice.
 */
final class LiquidityEventBuilder
{
    public function build(array $zones, float $currentPrice, float $atr, LiquidityProfile $profile): LiquidityEvent
    {
        $atr = $atr > 0 ? $atr : 1.0;

        $live = array_values(array_filter($zones, static fn (LiquidityZone $z) => ! $z->isConsumed()));
        $consumed = array_values(array_filter($zones, static fn (LiquidityZone $z) => $z->isConsumed()));

        $nearest = $this->nearest($live, $currentPrice);
        $nearestDist = $nearest ? abs($nearest->price - $currentPrice) / $atr : INF;

        // 1 · Testing — price is right at a live level.
        if ($nearest !== null && $nearestDist <= $profile->testBandAtr) {
            return new LiquidityEvent(
                LiquidityEventKind::Testing,
                'Price is testing the '.LiquidityLabels::noun($nearest->type).'.',
                $nearest,
            );
        }

        // 2 · Swept — a recently consumed level sits nearby (price has taken it).
        $nearestConsumed = $this->nearest($consumed, $currentPrice);
        if ($nearestConsumed !== null && abs($nearestConsumed->price - $currentPrice) / $atr <= $profile->approachBandAtr) {
            $dir = $nearestConsumed->price < $currentPrice ? 'below' : 'above';

            return new LiquidityEvent(
                LiquidityEventKind::Swept,
                'Recent liquidity was swept '.$dir.'.',
                $nearestConsumed,
            );
        }

        // 3 · Between — live liquidity within reach on both sides.
        $aboveNear = $this->hasSideWithin($live, $currentPrice, $atr, $profile->approachBandAtr, true);
        $belowNear = $this->hasSideWithin($live, $currentPrice, $atr, $profile->approachBandAtr, false);
        if ($aboveNear && $belowNear) {
            return new LiquidityEvent(LiquidityEventKind::Between, 'Price is moving between liquidity pools.', null);
        }

        // 4 · Approaching — nearing a live level.
        if ($nearest !== null && $nearestDist <= $profile->approachBandAtr) {
            return new LiquidityEvent(
                LiquidityEventKind::Approaching,
                'Price is approaching the '.LiquidityLabels::noun($nearest->type).'.',
                $nearest,
            );
        }

        // 5 · Vacuum — no relevant liquidity nearby.
        return new LiquidityEvent(LiquidityEventKind::Vacuum, 'Price is in a liquidity vacuum.', null);
    }

    /**
     * @param array<int, LiquidityZone> $zones
     */
    private function nearest(array $zones, float $currentPrice): ?LiquidityZone
    {
        if ($zones === []) {
            return null;
        }

        usort($zones, static fn (LiquidityZone $a, LiquidityZone $b) => [abs($a->price - $currentPrice), $a->price] <=> [abs($b->price - $currentPrice), $b->price]);

        return $zones[0];
    }

    /**
     * @param array<int, LiquidityZone> $zones
     */
    private function hasSideWithin(array $zones, float $currentPrice, float $atr, float $bandAtr, bool $above): bool
    {
        foreach ($zones as $z) {
            $onSide = $above ? $z->price > $currentPrice : $z->price < $currentPrice;
            if ($onSide && abs($z->price - $currentPrice) / $atr <= $bandAtr) {
                return true;
            }
        }

        return false;
    }
}
