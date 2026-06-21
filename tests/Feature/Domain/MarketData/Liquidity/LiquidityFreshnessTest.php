<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Services\LiquidityFreshnessCalculator;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityFreshnessTest extends TestCase
{
    use LiquidityFixtures;

    private function calc(): LiquidityFreshnessCalculator
    {
        return new LiquidityFreshnessCalculator;
    }

    public function test_recent_zone_is_fresh(): void
    {
        $candles = $this->flatCandles(30, 25000);
        $asOf = $candles[count($candles) - 1]->timestamp;

        // Formed one bar ago, well above the range (not swept).
        $zone = $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25200, formedAt: $candles[28]->timestamp);

        $assessed = $this->calc()->assess($zone, $candles, $this->sampleProfile(), $asOf);

        $this->assertSame(LiquidityFreshness::Fresh, $assessed->freshness);
        $this->assertSame(1, $assessed->age);
        $this->assertGreaterThan(0.9, $assessed->freshnessScore);
        $this->assertFalse($assessed->swept);
    }

    public function test_oi_decays_faster_than_price_at_the_same_age(): void
    {
        $candles = $this->flatCandles(30, 25000);
        $asOf = $candles[count($candles) - 1]->timestamp;
        $formed = $candles[0]->timestamp; // age 29

        $oi = $this->calc()->assess(
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25200, formedAt: $formed),
            $candles, $this->sampleProfile(), $asOf,
        );
        $price = $this->calc()->assess(
            $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25200, formedAt: $formed),
            $candles, $this->sampleProfile(), $asOf,
        );

        $this->assertLessThan($price->freshnessScore, $oi->freshnessScore);  // OI faded faster
        $this->assertSame(LiquidityFreshness::Aging, $oi->freshness);
        $this->assertSame(LiquidityFreshness::Fresh, $price->freshness);
    }

    public function test_consumed_when_price_trades_through_the_level(): void
    {
        $candles = $this->flatCandles(20, 25000);
        $asOf = $candles[count($candles) - 1]->timestamp;

        // Level at 25000 sits inside the [24995, 25005] range → price trades through it.
        $zone = $this->sampleZone(LiquiditySourceType::PrevDayHigh, price: 25000, formedAt: $candles[0]->timestamp);

        $assessed = $this->calc()->assess($zone, $candles, $this->sampleProfile(), $asOf);

        $this->assertTrue($assessed->swept);
        $this->assertSame(LiquidityFreshness::Consumed, $assessed->freshness);
        $this->assertNotNull($assessed->lastChangedAt); // sweep timestamp recorded
    }

    public function test_timeless_level_does_not_decay(): void
    {
        $candles = $this->flatCandles(30, 25000);
        $asOf = $candles[count($candles) - 1]->timestamp;

        // A round number above the range, with no formation time (timeless).
        $zone = $this->sampleZone(LiquiditySourceType::RoundNumber, price: 25200)->with(formedAt: null);

        $assessed = $this->calc()->assess($zone, $candles, $this->sampleProfile(), $asOf);

        $this->assertSame(0, $assessed->age);
        $this->assertSame(0.5, $assessed->freshnessScore); // neutral — no decay
        $this->assertFalse($assessed->swept);
    }

    public function test_is_deterministic(): void
    {
        $candles = $this->flatCandles(30, 25000);
        $asOf = $candles[count($candles) - 1]->timestamp;
        $zone = $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25200, formedAt: $candles[0]->timestamp);

        $a = $this->calc()->assess($zone, $candles, $this->sampleProfile(), $asOf);
        $b = $this->calc()->assess($zone, $candles, $this->sampleProfile(), $asOf);

        $this->assertSame($a->freshnessScore, $b->freshnessScore);
        $this->assertSame($a->freshness, $b->freshness);
    }
}
