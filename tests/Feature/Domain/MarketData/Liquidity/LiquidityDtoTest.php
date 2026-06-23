<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\DTOs\LiquidityContext;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityResult;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityDtoTest extends TestCase
{
    use LiquidityFixtures;

    public function test_zone_carries_the_required_fields_and_helpers(): void
    {
        $zone = $this->sampleZone(
            type: LiquiditySourceType::OiCallWall,
            price: 25000.0,
            contributingSources: [LiquiditySourceType::OiCallWall, LiquiditySourceType::RoundNumber],
        );

        $this->assertSame(25000.0, $zone->price);
        $this->assertSame(LiquidityCategory::Derivative, $zone->source);
        $this->assertSame(5, $zone->age);
        $this->assertTrue($zone->isConfluent());          // two contributing sources
        $this->assertFalse($zone->isConsumed());
    }

    public function test_consumed_zone_reports_consumed(): void
    {
        $zone = $this->sampleZone(freshness: LiquidityFreshness::Consumed, swept: true);

        $this->assertTrue($zone->isConsumed());
    }

    public function test_barrier_none_is_empty(): void
    {
        $barrier = Barrier::none();

        $this->assertFalse($barrier->hasZone());
        $this->assertNull($barrier->zone);
        $this->assertNull($barrier->reason);
    }

    public function test_degraded_result_is_honest_and_empty(): void
    {
        $result = LiquidityResult::degraded('NIFTY', CarbonImmutable::now(), Timeframe::M5, 'NO_PRICE_DATA');

        $this->assertFalse($result->hasData());
        $this->assertSame('NO_PRICE_DATA', $result->reason);
        $this->assertFalse($result->barrierAbove->hasZone());
        $this->assertFalse($result->barrierBelow->hasZone());
        $this->assertNull($result->nextEvent);
        $this->assertNull($result->marketContext);
        $this->assertSame([], $result->map->zones);
        $this->assertSame('le-1', $result->engineVersion);
    }

    public function test_result_fills_the_oe_liquidity_context_seam(): void
    {
        $result = LiquidityResult::degraded('NIFTY', CarbonImmutable::now(), Timeframe::M5, 'WARMUP');

        // OE↔LE fusion is deferred — the seam is preserved (empty) but present.
        $this->assertInstanceOf(LiquidityContext::class, $result->toLiquidityContext());
    }

    public function test_map_filters_by_role(): void
    {
        $major = $this->sampleZone(price: 25000, role: ZoneRole::Major);
        $nearest = $this->sampleZone(price: 24950, role: ZoneRole::Nearest);
        $map = new \App\Domain\MarketData\Liquidity\DTOs\LiquidityMap([$major, $nearest]);

        $this->assertCount(1, $map->byRole(ZoneRole::Major));
        $this->assertCount(1, $map->byRole(ZoneRole::Nearest));
        $this->assertCount(0, $map->byRole(ZoneRole::Swept));
    }
}
