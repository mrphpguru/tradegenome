<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use Carbon\CarbonImmutable;

/**
 * LE-1A Step 5 · assesses a single zone's freshness — Fresh / Aging / Consumed — and
 * fills `freshnessScore`, `age`, `swept`, and the sweep timestamp (`lastChangedAt`).
 * Per-zone and deterministic; no cross-zone comparison, no scoring, no ranking.
 *
 * Source-aware decay: age is counted in bars since formation (post-formation candles),
 * and the half-life is taken from the profile by tier — OI levels use a short half-life
 * (a wall is a *now* signal → decays fast), price levels a long one (a PDH stays
 * relevant for sessions → decays slow). Timeless levels (round numbers, no formedAt)
 * do not decay — they hold a neutral score. A level price has traded through since
 * formation is Consumed (swept), overriding the score.
 */
final class LiquidityFreshnessCalculator
{
    /** Neutral score for timeless levels (no formation time, e.g. round numbers). */
    private const TIMELESS_SCORE = 0.5;

    public function assess(LiquidityZone $zone, array $candles, LiquidityProfile $profile, CarbonImmutable $asOf): LiquidityZone
    {
        $candles = $this->upTo($candles, $asOf);
        $formedAt = $zone->formedAt;

        if ($formedAt === null) {
            $ageBars = 0;
            $score = self::TIMELESS_SCORE;
        } else {
            $post = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->gt($formedAt)));
            $ageBars = count($post);
            $halfLife = $this->halfLifeFor($zone, $profile);
            $score = pow(0.5, $ageBars / max(1e-9, $halfLife));
        }

        // Sweep is a price-POOL concept (price took the liquidity). An OI wall is option
        // positioning — its lifecycle is driven by OI (its recency half-life), not by price
        // wicking through the strike — so a derivative zone is never "consumed" by price.
        [$swept, $sweptAt] = $zone->source === LiquidityCategory::Derivative
            ? [false, null]
            : $this->detectSweep($zone, $candles, $formedAt);

        return $zone->with(
            age: $ageBars,
            freshnessScore: round($score, 4),
            freshness: LiquidityFreshness::fromScore($score, $swept),
            swept: $swept,
            lastChangedAt: $sweptAt ?? $zone->lastChangedAt,
        );
    }

    private function halfLifeFor(LiquidityZone $zone, LiquidityProfile $profile): float
    {
        $key = $zone->source === LiquidityCategory::Derivative ? 'oi' : 'price';

        return (float) ($profile->freshnessHalfLife[$key] ?? 120.0);
    }

    /**
     * A level is swept when price has traded THROUGH it since it formed — i.e. some
     * post-formation candle reached above it and some reached below it (price was on
     * both sides). Factual, deterministic; the forming bar itself is excluded.
     *
     * @param array<int, Candle> $candles
     * @return array{0: bool, 1: ?CarbonImmutable}
     */
    private function detectSweep(LiquidityZone $zone, array $candles, ?CarbonImmutable $formedAt): array
    {
        $window = $formedAt === null
            ? $candles
            : array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->gt($formedAt)));

        $price = $zone->price;
        $reachedAbove = false;
        $reachedBelow = false;
        $crossedAt = null;

        foreach ($window as $c) {
            $high = (float) $c->high;
            $low = (float) $c->low;
            if ($high >= $price) {
                $reachedAbove = true;
            }
            if ($low <= $price) {
                $reachedBelow = true;
            }
            if ($crossedAt === null && $low <= $price && $price <= $high) {
                $crossedAt = $c->timestamp;
            }
        }

        return [$reachedAbove && $reachedBelow, $crossedAt];
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, Candle>
     */
    private function upTo(array $candles, CarbonImmutable $asOf): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }
}
