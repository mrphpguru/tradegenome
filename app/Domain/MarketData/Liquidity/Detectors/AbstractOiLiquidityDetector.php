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
 * LE-1A Step 4 · shared mapping for the OI detectors — pulls its source's candidates
 * from LiquidityInputs and turns each into a LiquidityZone candidate, carrying the
 * candidate's RAW chain facts through `metadata` (e.g. OI size) for later steps.
 *
 * Only FACTUAL fields are set (type, price, direction vs current price, formedAt,
 * metadata). Everything that belongs to a later step — strength, confidence, freshness,
 * swept, touches, age, tier, role — is a neutral placeholder, NOT a computed value.
 * This is detection, not scoring.
 */
abstract class AbstractOiLiquidityDetector implements OiLiquidityDetector
{
    public function detect(LiquidityInputs $inputs): array
    {
        $zones = [];
        foreach ($inputs->forSource($this->source()) as $candidate) {
            $zones[] = $this->toZone($candidate, $inputs);
        }

        return $zones;
    }

    /**
     * The raw facts a detector preserves on the zone. Default: pass the candidate's
     * metadata through untouched. Migration overrides to expose origin/destination/
     * direction — factual only, never interpreted or scored.
     *
     * @return array<string, mixed>
     */
    protected function metadataFor(LiquidityCandidate $candidate): array
    {
        return $candidate->metadata;
    }

    private function toZone(LiquidityCandidate $candidate, LiquidityInputs $inputs): LiquidityZone
    {
        $date = $candidate->timestamp?->toDateString() ?? $inputs->asOf->toDateString();

        return new LiquidityZone(
            id: sprintf('%s:%.2f:%s', $candidate->source->value, $candidate->price, $date),
            type: $candidate->source,
            price: $candidate->price,
            strength: 0.0,                          // Step 5 (scoring)
            strengthIntrinsic: 0.0,                 // Step 5
            direction: ZoneDirection::relative($candidate->price, $inputs->currentPrice), // factual geometry
            source: $candidate->source->category(),
            confidence: 0.0,                        // Step 5
            age: 0,                                 // derived later; formedAt carries the truth
            freshness: LiquidityFreshness::Aging,   // placeholder — Step 5 (freshness)
            freshnessScore: 0.0,                    // Step 5
            formedAt: $candidate->timestamp,        // factual: chain capture time
            lastChangedAt: $candidate->timestamp,   // factual
            swept: false,                           // Step 5 (freshness/sweep)
            touches: 0,                             // not counted here
            tier: LiquidityTier::fromStrength(0.0), // placeholder follows the unscored strength
            role: ZoneRole::Latent,                 // unranked — map builder assigns roles later
            contributingSources: [$candidate->source], // no confluence merge yet
            breakdown: new StrengthBreakdown(0.0, 0.0, 0.0, 0.0, 0.0, 0.0),
            metadata: $this->metadataFor($candidate),
        );
    }
}
