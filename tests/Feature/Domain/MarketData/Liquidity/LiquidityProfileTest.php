<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityProfileTest extends TestCase
{
    use LiquidityFixtures;

    public function test_profile_constructs_with_phase1_defaults(): void
    {
        $profile = $this->sampleProfile('NIFTY');

        $this->assertSame('NIFTY', $profile->symbol);
        $this->assertCount(10, $profile->enabledSources);
    }

    public function test_toggle_reports_enabled_sources(): void
    {
        $profile = $this->sampleProfile();

        // Phase-1 sources are on...
        $this->assertTrue($profile->isEnabled(LiquiditySourceType::OiCallWall));
        $this->assertTrue($profile->isEnabled(LiquiditySourceType::OiMigrationZone));
        $this->assertTrue($profile->isEnabled(LiquiditySourceType::SwingHigh));

        // ...Phase-2/3 sources are defined but off.
        $this->assertFalse($profile->isEnabled(LiquiditySourceType::WeeklyHigh));
        $this->assertFalse($profile->isEnabled(LiquiditySourceType::EqualHighs));
    }

    public function test_profile_carries_freshness_and_scoring_params(): void
    {
        $profile = $this->sampleProfile();

        $this->assertArrayHasKey('oi', $profile->freshnessHalfLife);
        $this->assertArrayHasKey('price', $profile->freshnessHalfLife);
        $this->assertSame(0.1, $profile->consumedFloor);
        $this->assertArrayHasKey('confluence', $profile->strengthWeights);
    }
}
