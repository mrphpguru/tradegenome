<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Services\LiquidityScorer;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityScoringTest extends TestCase
{
    use LiquidityFixtures;

    private function scorer(): LiquidityScorer
    {
        return new LiquidityScorer;
    }

    public function test_distance_normalization_favours_nearer_levels(): void
    {
        $candles = $this->flatCandles(10, 25000);
        $profile = $this->sampleProfile();

        $near = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25010), $candles, 25000.0, 20.0, $profile,
        );
        $far = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25100), $candles, 25000.0, 20.0, $profile,
        );

        $this->assertGreaterThan($far->breakdown->proximity, $near->breakdown->proximity);
        $this->assertSame(0.0, $far->breakdown->proximity); // 5 ATR away → beyond the vacuum band
    }

    public function test_reaction_normalization_reflects_rejection_size(): void
    {
        $profile = $this->sampleProfile();

        // A calm series vs one with a large downward wick at the level.
        $flat = $this->flatCandles(6, 25000);
        $spike = $this->flatCandles(6, 25000);
        $spike[3] = $this->candle($spike[3]->timestamp, 25000, 25000, 24900, 24990); // 100-pt wick down

        $calm = $this->scorer()->score($this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25000), $flat, 25000.0, 20.0, $profile);
        $rejected = $this->scorer()->score($this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25000), $spike, 25000.0, 20.0, $profile);

        $this->assertGreaterThan($calm->breakdown->reaction, $rejected->breakdown->reaction);
        $this->assertSame(1.0, $rejected->breakdown->reaction); // ≥1 ATR rejection saturates
    }

    public function test_oi_size_factor_scales_with_open_interest(): void
    {
        $candles = $this->flatCandles(6, 25000);
        $profile = $this->sampleProfile();

        $big = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25200, metadata: ['oi' => 1_500_000]), $candles, 25000.0, 20.0, $profile,
        );
        $small = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25200, metadata: ['oi' => 150_000]), $candles, 25000.0, 20.0, $profile,
        );

        $this->assertGreaterThan($small->breakdown->oiSize, $big->breakdown->oiSize);
        $this->assertSame(1.0, $big->breakdown->oiSize);
    }

    public function test_price_zone_has_no_oi_component_but_is_still_scored(): void
    {
        $candles = $this->flatCandles(6, 25000);

        $zone = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25010), $candles, 25000.0, 20.0, $this->sampleProfile(),
        );

        $this->assertSame(0.0, $zone->breakdown->oiSize);     // OI inapplicable to a price zone
        $this->assertGreaterThan(0.0, $zone->strength);        // still scored (weights renormalised)
        $this->assertLessThanOrEqual(1.0, $zone->strength);
    }

    public function test_consumed_zone_is_demoted_by_freshness(): void
    {
        $candles = $this->flatCandles(6, 25000);
        $profile = $this->sampleProfile();

        $fresh = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25010, freshness: LiquidityFreshness::Fresh, freshnessScore: 0.9),
            $candles, 25000.0, 20.0, $profile,
        );
        $consumed = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25010, freshness: LiquidityFreshness::Consumed, freshnessScore: 0.9),
            $candles, 25000.0, 20.0, $profile,
        );

        // Same intrinsic factors, but the consumed multiplier collapses effective strength.
        $this->assertSame($fresh->strengthIntrinsic, $consumed->strengthIntrinsic);
        $this->assertLessThan($fresh->strength, $consumed->strength);
    }

    public function test_large_oi_wall_stays_visible(): void
    {
        $candles = $this->flatCandles(6, 25000);
        $profile = $this->sampleProfile();

        // A fresh 10M-OI call wall, 0.5 ATR away — must score as a significant level, not
        // be crushed by the price-action factors it cannot have (touches/reaction).
        $wall = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25010, freshness: LiquidityFreshness::Fresh, freshnessScore: 0.9, metadata: ['oi' => 10_000_000]),
            $candles, 25000.0, 20.0, $profile,
        );
        $tinyWall = $this->scorer()->score(
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25010, freshness: LiquidityFreshness::Fresh, freshnessScore: 0.9, metadata: ['oi' => 50_000]),
            $candles, 25000.0, 20.0, $profile,
        );

        $this->assertGreaterThan(0.6, $wall->strength);              // a genuine High-tier level
        $this->assertGreaterThan($tinyWall->strength, $wall->strength); // OI size drives visibility
        $this->assertSame(1.0, $wall->breakdown->oiSize);
    }

    public function test_scoring_is_deterministic(): void
    {
        $candles = $this->flatCandles(6, 25000);
        $profile = $this->sampleProfile();
        $zone = $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25010, metadata: ['oi' => 900_000]);

        $a = $this->scorer()->score($zone, $candles, 25000.0, 20.0, $profile);
        $b = $this->scorer()->score($zone, $candles, 25000.0, 20.0, $profile);

        $this->assertSame($a->strength, $b->strength);
        $this->assertSame($a->strengthIntrinsic, $b->strengthIntrinsic);
        $this->assertSame($a->breakdown->proximity, $b->breakdown->proximity);
    }
}
