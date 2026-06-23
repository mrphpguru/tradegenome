<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use Carbon\CarbonImmutable;

/**
 * LE-1 · one liquidity zone — the engine's atomic unit (LE-1 §6, LE-1A §7). Carries the
 * eight required fields (id, type, price, strength, direction, source, confidence, age)
 * plus the freshness dimension and the explainability/map extras. System language only;
 * LiquidityPresenter translates it for Card 1.
 *
 * `strength` is the EFFECTIVE composite (= strengthIntrinsic × the freshness multiplier)
 * — the headline 0..1 number; `strengthIntrinsic` is the pre-freshness significance.
 *
 * `metadata` carries source-specific RAW facts a detector preserves for later steps
 * (e.g. OI size, an OI-migration's origin/destination/direction) — never an
 * interpretation or score.
 *
 * @param array<int, LiquiditySourceType> $contributingSources
 * @param array<string, mixed> $metadata
 */
final readonly class LiquidityZone
{
    /**
     * @param array<int, LiquiditySourceType> $contributingSources
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,                       // deterministic: hash(source, priceBucket, tradingDate)
        public LiquiditySourceType $type,
        public float $price,
        public float $strength,                  // 0..1 effective composite (required "strength")
        public float $strengthIntrinsic,         // 0..1 before the freshness multiplier
        public ZoneDirection $direction,         // factual vs current price (required "direction")
        public LiquidityCategory $source,        // category/tier the zone came from (required "source")
        public float $confidence,                // 0..1 detection trust (separate from strength)
        public int $age,                         // bars since formed / last touched (required "age")
        public LiquidityFreshness $freshness,
        public float $freshnessScore,            // 0..1
        public ?CarbonImmutable $formedAt,
        public ?CarbonImmutable $lastChangedAt,
        public bool $swept,
        public int $touches,
        public LiquidityTier $tier,
        public ZoneRole $role,
        public array $contributingSources,       // LiquiditySourceType[] when merged by confluence
        public StrengthBreakdown $breakdown,
        public array $metadata = [],             // raw source-specific facts (e.g. OI size, migration origin/dest)
    ) {}

    /**
     * Readonly clone with named field overrides — used by the Step-5 freshness/scoring
     * services to return updated zones without restating all fields.
     *
     * @param mixed ...$o named overrides (e.g. ->with(strength: 0.8, tier: ...))
     */
    public function with(mixed ...$o): self
    {
        return new self(
            id: $o['id'] ?? $this->id,
            type: $o['type'] ?? $this->type,
            price: $o['price'] ?? $this->price,
            strength: $o['strength'] ?? $this->strength,
            strengthIntrinsic: $o['strengthIntrinsic'] ?? $this->strengthIntrinsic,
            direction: $o['direction'] ?? $this->direction,
            source: $o['source'] ?? $this->source,
            confidence: $o['confidence'] ?? $this->confidence,
            age: $o['age'] ?? $this->age,
            freshness: $o['freshness'] ?? $this->freshness,
            freshnessScore: $o['freshnessScore'] ?? $this->freshnessScore,
            formedAt: array_key_exists('formedAt', $o) ? $o['formedAt'] : $this->formedAt,
            lastChangedAt: array_key_exists('lastChangedAt', $o) ? $o['lastChangedAt'] : $this->lastChangedAt,
            swept: $o['swept'] ?? $this->swept,
            touches: $o['touches'] ?? $this->touches,
            tier: $o['tier'] ?? $this->tier,
            role: $o['role'] ?? $this->role,
            contributingSources: $o['contributingSources'] ?? $this->contributingSources,
            breakdown: $o['breakdown'] ?? $this->breakdown,
            metadata: $o['metadata'] ?? $this->metadata,
        );
    }

    public function isConsumed(): bool
    {
        return $this->freshness === LiquidityFreshness::Consumed;
    }

    /** True when more than one source merged at this price (confluence). */
    public function isConfluent(): bool
    {
        return count($this->contributingSources) > 1;
    }
}
