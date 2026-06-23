<?php

namespace App\Domain\MarketData\Liquidity\Builders;

use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Support\LiquidityLabels;

/**
 * LE-1A Step 6 · selects the nearest SIGNIFICANT liquidity above and below price from
 * the scored zones. Significance = strength at/above the profile floor; Consumed
 * (swept) zones are excluded — a taken level is no longer overhead. Each barrier is
 * explainable: price + strength + confidence + a factual `whySignificant[]` (the zone's
 * source(s), plus a freshness note). No advice, no predictions, no ranking of trades.
 */
final class BarrierBuilder
{
    /**
     * @param array<int, LiquidityZone> $zones
     * @return array{above: Barrier, below: Barrier}
     */
    public function build(array $zones, float $currentPrice, float $atr, LiquidityProfile $profile): array
    {
        return [
            'above' => $this->nearestSignificant($zones, $currentPrice, $atr, $profile, ZoneDirection::Above),
            'below' => $this->nearestSignificant($zones, $currentPrice, $atr, $profile, ZoneDirection::Below),
        ];
    }

    /**
     * @param array<int, LiquidityZone> $zones
     */
    private function nearestSignificant(array $zones, float $currentPrice, float $atr, LiquidityProfile $profile, ZoneDirection $side): Barrier
    {
        $atr = $atr > 0 ? $atr : 1.0;

        $candidates = array_values(array_filter(
            $zones,
            fn (LiquidityZone $z) => $z->direction === $side
                && ! $z->isConsumed()
                && $z->strength >= $profile->barrierFloor,
        ));

        if ($candidates === []) {
            return Barrier::none();
        }

        usort($candidates, static fn (LiquidityZone $a, LiquidityZone $b) => [abs($a->price - $currentPrice), $a->price] <=> [abs($b->price - $currentPrice), $b->price]);
        $zone = $candidates[0];

        $why = $this->whySignificant($zone);

        return new Barrier(
            zone: $zone,
            reason: implode(' · ', $why),
            confidence: $zone->confidence,
            distanceAtr: round(($zone->price - $currentPrice) / $atr, 4),
            whySignificant: $why,
        );
    }

    /**
     * @return array<int, string>
     */
    private function whySignificant(LiquidityZone $zone): array
    {
        $why = [];
        foreach ($zone->contributingSources as $source) {
            $why[] = ucfirst(LiquidityLabels::noun($source));
        }
        if ($zone->freshness === LiquidityFreshness::Fresh) {
            $why[] = 'Recently formed';
        }

        return $why;
    }
}
