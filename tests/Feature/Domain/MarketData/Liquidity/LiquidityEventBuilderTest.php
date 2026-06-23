<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Builders\LiquidityEventBuilder;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityEventBuilderTest extends TestCase
{
    use LiquidityFixtures;

    private function zone(LiquiditySourceType $type, float $price, bool $above, bool $consumed = false): LiquidityZone
    {
        return $this->sampleZone(
            $type,
            price: $price,
            direction: $above ? ZoneDirection::Above : ZoneDirection::Below,
            freshness: $consumed ? LiquidityFreshness::Consumed : LiquidityFreshness::Fresh,
            swept: $consumed,
        );
    }

    public function test_no_liquidity_is_a_vacuum(): void
    {
        $e = (new LiquidityEventBuilder)->build([], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Vacuum, $e->kind);
    }

    public function test_testing_when_price_is_at_a_level(): void
    {
        // 25004 is 0.2 ATR away (≤ testBand 0.25).
        $e = (new LiquidityEventBuilder)->build([$this->zone(LiquiditySourceType::PrevDayHigh, 25004, true)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Testing, $e->kind);
        $this->assertSame('Price is testing the previous day high.', $e->label);
    }

    public function test_approaching_within_the_band(): void
    {
        // 25010 is 0.5 ATR away (> testBand, ≤ approachBand 1.0).
        $e = (new LiquidityEventBuilder)->build([$this->zone(LiquiditySourceType::OiCallWall, 25010, true)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Approaching, $e->kind);
        $this->assertSame('Price is approaching the call wall.', $e->label);
    }

    public function test_between_pools(): void
    {
        $zones = [$this->zone(LiquiditySourceType::OiCallWall, 25010, true), $this->zone(LiquiditySourceType::OiPutWall, 24990, false)];

        $e = (new LiquidityEventBuilder)->build($zones, 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Between, $e->kind);
    }

    public function test_swept_when_a_consumed_level_is_near(): void
    {
        $e = (new LiquidityEventBuilder)->build([$this->zone(LiquiditySourceType::PrevDayLow, 24990, false, consumed: true)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Swept, $e->kind);
        $this->assertSame('Recent liquidity was swept below.', $e->label);
    }

    public function test_vacuum_when_all_zones_are_far(): void
    {
        // 25060 is 3 ATR away (> vacuum/approach bands).
        $e = (new LiquidityEventBuilder)->build([$this->zone(LiquiditySourceType::OiCallWall, 25060, true)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(LiquidityEventKind::Vacuum, $e->kind);
    }

    public function test_is_deterministic(): void
    {
        $zones = [$this->zone(LiquiditySourceType::OiCallWall, 25010, true)];

        $a = (new LiquidityEventBuilder)->build($zones, 25000.0, 20.0, $this->sampleProfile());
        $b = (new LiquidityEventBuilder)->build($zones, 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame($a->kind, $b->kind);
        $this->assertSame($a->label, $b->label);
    }
}
