<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\DTOs\StrengthBreakdown;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;

trait LiquidityFixtures
{
    protected function sampleProfile(string $symbol = 'NIFTY'): LiquidityProfile
    {
        return new LiquidityProfile(
            symbol: $symbol,
            assetClass: 'index',
            market: Market::NSE,
            workingTimeframe: Timeframe::M5,
            enabledSources: LiquiditySourceType::phase1Defaults(),
            strengthWeights: ['recency' => 0.2, 'touches' => 0.2, 'reaction' => 0.2, 'oiSize' => 0.15, 'proximity' => 0.15, 'confluence' => 0.1],
            roundStep: 100.0,
            swingLookback: 5,
            mergeToleranceAtr: 0.25,
            equalLevelToleranceAtr: 0.15,
            barrierFloor: 0.4,
            testBandAtr: 0.25,
            approachBandAtr: 1.0,
            vacuumBandAtr: 2.0,
            freshnessHalfLife: ['price' => 120.0, 'oi' => 24.0],
            consumedFloor: 0.1,
            freshnessMultiplier: ['freshMax' => 1.2, 'agingMin' => 0.6, 'consumed' => 0.1],
            warmupBars: 20,
            staleAfterMinutes: 15,
        );
    }

    /**
     * @param array<int, LiquiditySourceType> $contributingSources
     */
    protected function sampleZone(
        LiquiditySourceType $type = LiquiditySourceType::OiCallWall,
        float $price = 25000.0,
        float $strength = 0.8,
        ZoneDirection $direction = ZoneDirection::Above,
        LiquidityFreshness $freshness = LiquidityFreshness::Fresh,
        bool $swept = false,
        ZoneRole $role = ZoneRole::Major,
        array $contributingSources = [LiquiditySourceType::OiCallWall],
    ): LiquidityZone {
        return new LiquidityZone(
            id: 'zone-'.$type->value.'-'.$price,
            type: $type,
            price: $price,
            strength: $strength,
            strengthIntrinsic: 0.7,
            direction: $direction,
            source: $type->category(),
            confidence: 0.9,
            age: 5,
            freshness: $freshness,
            freshnessScore: 0.9,
            formedAt: CarbonImmutable::create(2026, 6, 15, 9, 30, 0, 'Asia/Kolkata'),
            lastChangedAt: CarbonImmutable::create(2026, 6, 15, 13, 0, 0, 'Asia/Kolkata'),
            swept: $swept,
            touches: 3,
            tier: LiquidityTier::fromStrength($strength),
            role: $role,
            contributingSources: $contributingSources,
            breakdown: new StrengthBreakdown(0.8, 0.6, 0.5, 0.9, 0.4, 0.3),
        );
    }
}
