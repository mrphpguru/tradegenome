<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Services\LiquidityConfluenceMerger;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityConfluenceMergerTest extends TestCase
{
    use LiquidityFixtures;

    private function merger(): LiquidityConfluenceMerger
    {
        return new LiquidityConfluenceMerger;
    }

    public function test_coincident_levels_merge_into_one_zone_preserving_sources(): void
    {
        // Session low + swing low at ~the same price → one zone listing both sources.
        $zones = [
            $this->sampleZone(LiquiditySourceType::SessionLow, price: 23902, direction: ZoneDirection::Below, contributingSources: [LiquiditySourceType::SessionLow]),
            $this->sampleZone(LiquiditySourceType::SwingLow, price: 23902, direction: ZoneDirection::Below, contributingSources: [LiquiditySourceType::SwingLow]),
        ];

        $merged = $this->merger()->merge($zones, 24000.0, 30.0, $this->sampleProfile());

        $this->assertCount(1, $merged);
        $this->assertEqualsCanonicalizing(
            [LiquiditySourceType::SessionLow, LiquiditySourceType::SwingLow],
            $merged[0]->contributingSources,
        );
    }

    public function test_distant_levels_do_not_merge(): void
    {
        $zones = [
            $this->sampleZone(LiquiditySourceType::SessionLow, price: 23902, direction: ZoneDirection::Below),
            $this->sampleZone(LiquiditySourceType::SwingLow, price: 23800, direction: ZoneDirection::Below), // >tolerance away
        ];

        $merged = $this->merger()->merge($zones, 24000.0, 30.0, $this->sampleProfile()); // tol = 0.25*30 = 7.5 pts

        $this->assertCount(2, $merged);
    }

    public function test_merge_keeps_the_largest_oi_and_anchors_on_priority(): void
    {
        // A call wall + a round number at the same price → anchor is the wall (priority), OI kept.
        $zones = [
            $this->sampleZone(LiquiditySourceType::RoundNumber, price: 24000, direction: ZoneDirection::Above, contributingSources: [LiquiditySourceType::RoundNumber]),
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 24000, direction: ZoneDirection::Above, contributingSources: [LiquiditySourceType::OiCallWall], metadata: ['oi' => 9_000_000]),
        ];

        $merged = $this->merger()->merge($zones, 23900.0, 30.0, $this->sampleProfile());

        $this->assertCount(1, $merged);
        $this->assertSame(LiquiditySourceType::OiCallWall, $merged[0]->type); // wall anchors
        $this->assertSame(9_000_000, $merged[0]->metadata['oi']);
    }

    public function test_levels_on_opposite_sides_of_price_never_merge(): void
    {
        // 24,047 (above) and 24,042 (below) are within tolerance but straddle the price —
        // resistance must not absorb support.
        $zones = [
            $this->sampleZone(LiquiditySourceType::SessionHigh, price: 24047, direction: ZoneDirection::Above),
            $this->sampleZone(LiquiditySourceType::PrevDayLow, price: 24042, direction: ZoneDirection::Below),
        ];

        $merged = $this->merger()->merge($zones, 24043.0, 30.0, $this->sampleProfile());

        $this->assertCount(2, $merged);
    }

    public function test_is_deterministic(): void
    {
        $zones = [
            $this->sampleZone(LiquiditySourceType::SessionLow, price: 23902, direction: ZoneDirection::Below),
            $this->sampleZone(LiquiditySourceType::SwingLow, price: 23902, direction: ZoneDirection::Below),
        ];

        $a = $this->merger()->merge($zones, 24000.0, 30.0, $this->sampleProfile());
        $b = $this->merger()->merge($zones, 24000.0, 30.0, $this->sampleProfile());

        $this->assertSame($a[0]->price, $b[0]->price);
        $this->assertSame($a[0]->type, $b[0]->type);
    }
}
