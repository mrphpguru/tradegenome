<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Builders\MarketContextBuilder;
use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class MarketContextBuilderTest extends TestCase
{
    use LiquidityFixtures;

    private function barrier(float $distanceAtr, bool $above): Barrier
    {
        $zone = $this->sampleZone(
            $above ? LiquiditySourceType::OiCallWall : LiquiditySourceType::OiPutWall,
            direction: $above ? ZoneDirection::Above : ZoneDirection::Below,
        );

        return new Barrier(zone: $zone, reason: 'r', confidence: 0.9, distanceAtr: $distanceAtr, whySignificant: ['x']);
    }

    public function test_closer_to_support_when_below_barrier_is_nearer(): void
    {
        $ctx = (new MarketContextBuilder)->build($this->barrier(1.8, true), $this->barrier(-0.2, false), $this->sampleProfile());

        $this->assertSame('Closer to support', $ctx->label);
    }

    public function test_closer_to_resistance_when_above_barrier_is_nearer(): void
    {
        $ctx = (new MarketContextBuilder)->build($this->barrier(0.2, true), $this->barrier(-1.8, false), $this->sampleProfile());

        $this->assertSame('Closer to resistance', $ctx->label);
    }

    public function test_balanced_between_pools(): void
    {
        $ctx = (new MarketContextBuilder)->build($this->barrier(1.0, true), $this->barrier(-1.0, false), $this->sampleProfile());

        $this->assertSame('Balanced between liquidity pools', $ctx->label);
        $this->assertSame(0.5, $ctx->balance);
    }

    public function test_tight_pocket(): void
    {
        // Both barriers within ~half an ATR → total ≤ approachBandAtr (1.0).
        $ctx = (new MarketContextBuilder)->build($this->barrier(0.3, true), $this->barrier(-0.3, false), $this->sampleProfile());

        $this->assertSame('Trading inside liquidity pocket', $ctx->label);
    }

    public function test_no_barriers_is_open_space(): void
    {
        $ctx = (new MarketContextBuilder)->build(Barrier::none(), Barrier::none(), $this->sampleProfile());

        $this->assertSame('In open space', $ctx->label);
    }

    public function test_single_sided_barriers(): void
    {
        $onlyBelow = (new MarketContextBuilder)->build(Barrier::none(), $this->barrier(-1.5, false), $this->sampleProfile());
        $onlyAbove = (new MarketContextBuilder)->build($this->barrier(1.5, true), Barrier::none(), $this->sampleProfile());

        $this->assertSame('Closer to support', $onlyBelow->label);
        $this->assertSame('Closer to resistance', $onlyAbove->label);
    }

    public function test_is_deterministic(): void
    {
        $above = $this->barrier(1.8, true);
        $below = $this->barrier(-0.2, false);

        $a = (new MarketContextBuilder)->build($above, $below, $this->sampleProfile());
        $b = (new MarketContextBuilder)->build($above, $below, $this->sampleProfile());

        $this->assertSame($a->label, $b->label);
        $this->assertSame($a->balance, $b->balance);
    }
}
