<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\DTOs\StrengthBreakdown;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;

/**
 * LE-1A Step 5 · scores a single zone's Liquidity Strength from five factors —
 * Recency, Distance, Touches, Reaction Magnitude, OI Size — blended by the profile's
 * weights, then modulated by freshness. Per-zone and deterministic: every factor is a
 * function of THIS zone vs price/candles, never of other zones. No confluence, no
 * ranking, no major/nearest, no barriers. Expects freshness to have been assessed first
 * (reads `freshnessScore`/`freshness`).
 *
 * `strengthIntrinsic` is the weighted factor blend; `strength` (effective) is that
 * times the freshness multiplier. Inapplicable factors (OI Size on a price zone) drop
 * out and the remaining weights are renormalised — never silently penalised.
 */
final class LiquidityScorer
{
    /** Provisional OI normalization scale (a large index wall); per-profile later. */
    private const OI_REFERENCE = 1_500_000.0;

    private const TOUCH_SATURATION = 3.0;       // touches at/above this score the factor at 1
    private const REACTION_SATURATION_ATR = 1.0; // a 1-ATR rejection wick scores reaction at 1
    private const TOUCH_TOLERANCE_ATR = 0.05;    // how close a candle must come to count as a touch

    private const CONFLUENCE_SATURATION = 2.0;   // 3+ merged sources saturate the confluence factor

    public function score(LiquidityZone $zone, array $candles, float $currentPrice, float $atr, LiquidityProfile $profile): LiquidityZone
    {
        $atr = $atr > 0 ? $atr : 1.0;
        $touches = $this->countTouches($zone->price, $candles, $atr);

        $factors = [
            'recency' => $this->clamp($zone->freshnessScore),                       // from the freshness calc
            'proximity' => $this->distanceFactor($zone->price, $currentPrice, $atr, $profile),
            'touches' => $this->clamp($touches / self::TOUCH_SATURATION),
            'reaction' => $this->reactionFactor($zone->price, $candles, $atr),
            'oiSize' => $this->oiFactor($zone),
            'confluence' => $this->confluenceFactor($zone),
        ];

        // Per-category factors: an OI wall is a derivative concept — it is scored on OI
        // size, recency and proximity, NOT on price touches/reaction (which only describe
        // a price-structure level). This keeps a large institutional wall visible without
        // any hardcoded special-case — it simply isn't penalised for a metric it can't have.
        $applicable = $zone->source === LiquidityCategory::Derivative
            ? ['recency', 'proximity', 'oiSize', 'confluence']
            : ['recency', 'proximity', 'touches', 'reaction', 'confluence'];

        $intrinsic = $this->weightedBlend($factors, $applicable, $profile->strengthWeights);
        $strength = $this->clamp($intrinsic * $this->freshnessMultiplier($zone, $profile));

        return $zone->with(
            strengthIntrinsic: round($intrinsic, 4),
            strength: round($strength, 4),
            confidence: round(min(1.0, 0.6 + 0.08 * $touches), 4),
            touches: $touches,
            tier: LiquidityTier::fromStrength($strength),
            breakdown: new StrengthBreakdown(
                recency: round($factors['recency'], 4),
                touches: round($factors['touches'], 4),
                reaction: round($factors['reaction'], 4),
                oiSize: round($factors['oiSize'], 4),
                proximity: round($factors['proximity'], 4),
                confluence: round($factors['confluence'], 4),
            ),
        );
    }

    private function distanceFactor(float $price, float $currentPrice, float $atr, LiquidityProfile $profile): float
    {
        $distAtr = abs($price - $currentPrice) / $atr;
        $far = $profile->vacuumBandAtr > 0 ? $profile->vacuumBandAtr : 2.0;

        return $this->clamp(1.0 - $distAtr / $far);
    }

    /**
     * @param array<int, Candle> $candles
     */
    private function countTouches(float $price, array $candles, float $atr): int
    {
        $tol = $atr * self::TOUCH_TOLERANCE_ATR;
        $count = 0;
        foreach ($candles as $c) {
            if ((float) $c->low - $tol <= $price && $price <= (float) $c->high + $tol) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Largest rejection wick at the level among touching candles, in ATR units.
     *
     * @param array<int, Candle> $candles
     */
    private function reactionFactor(float $price, array $candles, float $atr): float
    {
        $tol = $atr * self::TOUCH_TOLERANCE_ATR;
        $best = 0.0;
        foreach ($candles as $c) {
            $high = (float) $c->high;
            $low = (float) $c->low;
            if ($low - $tol <= $price && $price <= $high + $tol) {
                $best = max($best, $high - $price, $price - $low);
            }
        }

        return $this->clamp(($best / $atr) / self::REACTION_SATURATION_ATR);
    }

    private function oiFactor(LiquidityZone $zone): float
    {
        $oi = $zone->metadata['oi'] ?? null;

        return $oi === null ? 0.0 : $this->clamp((float) $oi / self::OI_REFERENCE);
    }

    /** Confluence: more independent sources merged at one price = a stronger pool. */
    private function confluenceFactor(LiquidityZone $zone): float
    {
        return $this->clamp((count($zone->contributingSources) - 1) / self::CONFLUENCE_SATURATION);
    }

    /**
     * @param array<string, float> $factors
     * @param array<int, string> $applicable
     * @param array<string, float> $weights
     */
    private function weightedBlend(array $factors, array $applicable, array $weights): float
    {
        $sum = 0.0;
        $weightSum = 0.0;
        foreach ($applicable as $key) {
            $w = (float) ($weights[$key] ?? 0.0);
            $sum += $w * $factors[$key];
            $weightSum += $w;
        }

        return $weightSum > 0 ? $this->clamp($sum / $weightSum) : 0.0;
    }

    private function freshnessMultiplier(LiquidityZone $zone, LiquidityProfile $profile): float
    {
        $m = $profile->freshnessMultiplier;
        $freshMax = (float) ($m['freshMax'] ?? 1.2);
        $agingMin = (float) ($m['agingMin'] ?? 0.6);
        $consumed = (float) ($m['consumed'] ?? 0.1);

        return match ($zone->freshness) {
            LiquidityFreshness::Consumed => $consumed,
            LiquidityFreshness::Fresh => 1.0 + ($freshMax - 1.0) * $zone->freshnessScore,
            LiquidityFreshness::Aging => $agingMin + (1.0 - $agingMin) * $zone->freshnessScore,
        };
    }

    private function clamp(float $x): float
    {
        return max(0.0, min(1.0, $x));
    }
}
