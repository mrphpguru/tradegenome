<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityCandidate;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\DTOs\StrengthBreakdown;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;

/**
 * LE-1A Step 3 · shared mapping for every price detector — pulls its source's candidates
 * from LiquidityInputs and turns each into a LiquidityZone candidate. The mapping is
 * identical across the seven price sources, so the concrete detectors differ only in
 * `source()`.
 *
 * Only FACTUAL fields are set (type, price, direction vs current price, formedAt). Every
 * field that belongs to a later step — strength, strengthIntrinsic, confidence, freshness,
 * freshnessScore, swept, touches, age, tier, role — is a neutral placeholder, NOT a
 * computed value. This is detection, not scoring.
 */
abstract class AbstractPriceLiquidityDetector implements PriceLiquidityDetector
{
    public function detect(LiquidityInputs $inputs): array
    {
        $zones = [];
        foreach ($inputs->forSource($this->source()) as $candidate) {
            $zones[] = $this->toZone($candidate, $inputs);
        }

        return $zones;
    }

    private function toZone(LiquidityCandidate $candidate, LiquidityInputs $inputs): LiquidityZone
    {
        $date = $candidate->timestamp?->toDateString() ?? $inputs->asOf->toDateString();

        return new LiquidityZone(
            id: sprintf('%s:%.2f:%s', $candidate->source->value, $candidate->price, $date),
            type: $candidate->source,
            price: $candidate->price,
            strength: 0.0,                          // Step 5 (scoring) — not computed here
            strengthIntrinsic: 0.0,                 // Step 5
            direction: ZoneDirection::relative($candidate->price, $inputs->currentPrice), // factual geometry
            source: $candidate->source->category(),
            confidence: 0.0,                        // Step 5
            age: 0,                                 // age-in-bars derived later; formedAt carries the truth
            freshness: LiquidityFreshness::Aging,   // placeholder — Step 5 (freshness) assigns the real state
            freshnessScore: 0.0,                    // Step 5
            formedAt: $candidate->timestamp,        // factual: when the level formed
            lastChangedAt: $candidate->timestamp,   // factual
            swept: false,                           // Step 5 (freshness/sweep)
            touches: 0,                             // not counted here (detectors see candidates, not candles)
            tier: LiquidityTier::fromStrength(0.0), // placeholder follows the unscored strength
            role: ZoneRole::Latent,                 // unranked — the map builder assigns roles later
            contributingSources: [$candidate->source], // no confluence merge yet
            breakdown: new StrengthBreakdown(0.0, 0.0, 0.0, 0.0, 0.0, 0.0),
        );
    }
}
