<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use Tests\TestCase;

class LiquidityEnumsTest extends TestCase
{
    public function test_all_fifteen_sources_exist(): void
    {
        $this->assertCount(15, LiquiditySourceType::cases());
    }

    public function test_source_category_mapping(): void
    {
        $this->assertSame(LiquidityCategory::Structural, LiquiditySourceType::PrevDayHigh->category());
        $this->assertSame(LiquidityCategory::Structural, LiquiditySourceType::SwingLow->category());
        $this->assertSame(LiquidityCategory::Structural, LiquiditySourceType::GapArea->category());
        $this->assertSame(LiquidityCategory::Psychological, LiquiditySourceType::RoundNumber->category());
        $this->assertSame(LiquidityCategory::Derivative, LiquiditySourceType::OiCallWall->category());
        $this->assertSame(LiquidityCategory::Derivative, LiquiditySourceType::OiMigrationZone->category());
    }

    public function test_only_oi_sources_are_derivative(): void
    {
        $this->assertTrue(LiquiditySourceType::OiPutWall->isDerivative());
        $this->assertTrue(LiquiditySourceType::OiMigrationZone->isDerivative());
        $this->assertFalse(LiquiditySourceType::RoundNumber->isDerivative());
        $this->assertFalse(LiquiditySourceType::WeeklyHigh->isDerivative());
    }

    public function test_phase1_defaults_are_the_ten_sources_including_oi_migration(): void
    {
        $defaults = LiquiditySourceType::phase1Defaults();

        $this->assertCount(10, $defaults);
        $this->assertContains(LiquiditySourceType::OiMigrationZone, $defaults); // promoted to Phase 1
        $this->assertContains(LiquiditySourceType::OiCallWall, $defaults);
        $this->assertContains(LiquiditySourceType::SwingHigh, $defaults);

        // Phase 2/3 sources stay in the taxonomy but are NOT enabled by default.
        $this->assertNotContains(LiquiditySourceType::WeeklyHigh, $defaults);
        $this->assertNotContains(LiquiditySourceType::GapArea, $defaults);
        $this->assertNotContains(LiquiditySourceType::EqualHighs, $defaults);
    }

    public function test_zone_direction_is_factual_vs_price(): void
    {
        $this->assertSame(ZoneDirection::Above, ZoneDirection::relative(25000, 24900));
        $this->assertSame(ZoneDirection::Below, ZoneDirection::relative(24800, 24900));
        $this->assertSame(ZoneDirection::At, ZoneDirection::relative(24905, 24900, 10));
    }

    public function test_tier_from_strength_boundaries(): void
    {
        $this->assertSame(LiquidityTier::High, LiquidityTier::fromStrength(0.66));
        $this->assertSame(LiquidityTier::Medium, LiquidityTier::fromStrength(0.33));
        $this->assertSame(LiquidityTier::Medium, LiquidityTier::fromStrength(0.65));
        $this->assertSame(LiquidityTier::Low, LiquidityTier::fromStrength(0.32));
    }

    public function test_freshness_from_score_and_sweep(): void
    {
        $this->assertSame(LiquidityFreshness::Fresh, LiquidityFreshness::fromScore(0.9, false));
        $this->assertSame(LiquidityFreshness::Aging, LiquidityFreshness::fromScore(0.4, false));
        $this->assertSame(LiquidityFreshness::Consumed, LiquidityFreshness::fromScore(0.9, true)); // sweep wins
    }

    public function test_event_kind_freshness_flag(): void
    {
        $this->assertTrue(LiquidityEventKind::Formed->isFreshnessDriven());
        $this->assertTrue(LiquidityEventKind::Swept->isFreshnessDriven());
        $this->assertFalse(LiquidityEventKind::Approaching->isFreshnessDriven());
    }
}
