<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Builders\BarrierBuilder;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class BarrierBuilderTest extends TestCase
{
    use LiquidityFixtures;

    private function above(float $price, float $strength = 0.8, LiquidityFreshness $freshness = LiquidityFreshness::Fresh, bool $swept = false): \App\Domain\MarketData\Liquidity\DTOs\LiquidityZone
    {
        return $this->sampleZone(LiquiditySourceType::OiCallWall, price: $price, strength: $strength, direction: ZoneDirection::Above, freshness: $freshness, swept: $swept);
    }

    private function below(float $price, float $strength = 0.8): \App\Domain\MarketData\Liquidity\DTOs\LiquidityZone
    {
        return $this->sampleZone(LiquiditySourceType::OiPutWall, price: $price, strength: $strength, direction: ZoneDirection::Below);
    }

    public function test_no_liquidity_yields_empty_barriers(): void
    {
        $b = (new BarrierBuilder)->build([], 25000.0, 20.0, $this->sampleProfile());

        $this->assertFalse($b['above']->hasZone());
        $this->assertFalse($b['below']->hasZone());
    }

    public function test_single_zone_becomes_a_barrier_with_explanation(): void
    {
        $b = (new BarrierBuilder)->build([$this->above(25050)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertTrue($b['above']->hasZone());
        $this->assertSame(25050.0, $b['above']->zone->price);
        $this->assertSame(0.8, $b['above']->zone->strength);
        $this->assertSame(0.9, $b['above']->confidence);
        $this->assertContains('Call wall', $b['above']->whySignificant);
        $this->assertSame(2.5, $b['above']->distanceAtr); // (25050-25000)/20
        $this->assertFalse($b['below']->hasZone());
    }

    public function test_selects_nearest_significant_above(): void
    {
        $b = (new BarrierBuilder)->build([$this->above(25100), $this->above(25050)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(25050.0, $b['above']->zone->price);
    }

    public function test_consumed_zones_are_excluded(): void
    {
        $zones = [
            $this->above(25050, freshness: LiquidityFreshness::Consumed, swept: true), // nearer but swept
            $this->above(25100),
        ];

        $b = (new BarrierBuilder)->build($zones, 25000.0, 20.0, $this->sampleProfile());

        $this->assertSame(25100.0, $b['above']->zone->price); // skipped the consumed nearer level
    }

    public function test_zones_below_the_strength_floor_are_excluded(): void
    {
        $b = (new BarrierBuilder)->build([$this->above(25050, strength: 0.3)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertFalse($b['above']->hasZone()); // 0.3 < barrierFloor 0.4
    }

    public function test_below_barrier_has_negative_distance(): void
    {
        $b = (new BarrierBuilder)->build([$this->below(24950)], 25000.0, 20.0, $this->sampleProfile());

        $this->assertTrue($b['below']->hasZone());
        $this->assertSame(-2.5, $b['below']->distanceAtr);
    }

    public function test_is_deterministic(): void
    {
        $zones = [$this->above(25050), $this->below(24950)];
        $p = $this->sampleProfile();

        $a = (new BarrierBuilder)->build($zones, 25000.0, 20.0, $p);
        $b = (new BarrierBuilder)->build($zones, 25000.0, 20.0, $p);

        $this->assertSame($a['above']->zone->price, $b['above']->zone->price);
        $this->assertSame($a['above']->whySignificant, $b['above']->whySignificant);
    }
}
