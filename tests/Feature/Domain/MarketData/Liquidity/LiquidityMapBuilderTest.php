<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Builders\LiquidityMapBuilder;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityMapBuilderTest extends TestCase
{
    use LiquidityFixtures;

    private function zone(float $price, float $strength, bool $above, bool $consumed = false): LiquidityZone
    {
        return $this->sampleZone(
            $above ? LiquiditySourceType::OiCallWall : LiquiditySourceType::OiPutWall,
            price: $price,
            strength: $strength,
            direction: $above ? ZoneDirection::Above : ZoneDirection::Below,
            freshness: $consumed ? LiquidityFreshness::Consumed : LiquidityFreshness::Fresh,
            swept: $consumed,
        );
    }

    /** @return array<int, float> */
    private function pricesWithRole(array $zones, ZoneRole $role): array
    {
        return array_map(static fn ($z) => $z->price, array_values(array_filter($zones, static fn ($z) => $z->role === $role)));
    }

    public function test_no_liquidity_yields_empty_map(): void
    {
        $this->assertSame([], (new LiquidityMapBuilder)->build([], 25000.0)->zones);
    }

    public function test_map_is_curated_to_major_and_nearest_each_side(): void
    {
        // 3 live above, 3 live below — the map keeps only nearest + strongest (non-nearest) per side.
        $zones = [
            $this->zone(25020, 0.50, true),  // nearest above
            $this->zone(25200, 0.95, true),  // major above
            $this->zone(25400, 0.70, true),  // dropped
            $this->zone(24980, 0.50, false), // nearest below
            $this->zone(24700, 0.92, false), // major below
            $this->zone(24600, 0.60, false), // dropped
        ];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);
        $prices = array_map(static fn ($z) => $z->price, $map->zones);

        $this->assertLessThanOrEqual(10, count($map->zones));
        $this->assertEqualsCanonicalizing([25200.0, 25020.0, 24980.0, 24700.0], $prices); // nearest + major each side
        $this->assertNotContains(25400.0, $prices); // farther/weaker zones dropped
        $this->assertNotContains(24600.0, $prices);
    }

    public function test_major_and_nearest_are_distinct_per_side(): void
    {
        $zones = [
            $this->zone(25020, 0.50, true),  // nearest above
            $this->zone(25200, 0.95, true),  // major above
            $this->zone(24980, 0.50, false), // nearest below
            $this->zone(24700, 0.92, false), // major below
        ];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);
        $nearest = $this->pricesWithRole($map->zones, ZoneRole::Nearest);
        $major = $this->pricesWithRole($map->zones, ZoneRole::Major);

        sort($nearest);
        sort($major);
        $this->assertSame([24980.0, 25020.0], $nearest);
        $this->assertSame([24700.0, 25200.0], $major);
        $this->assertSame([], array_intersect($nearest, $major)); // Major != Nearest
    }

    public function test_swept_is_collapsed_to_a_single_most_recent_entry(): void
    {
        $zones = [
            $this->zone(25020, 0.6, true),
            $this->zone(24980, 0.6, false),
            $this->zone(24950, 0.7, false, consumed: true),
            $this->zone(24900, 0.7, false, consumed: true),
            $this->zone(24850, 0.7, false, consumed: true),
        ];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);

        $this->assertCount(1, $this->pricesWithRole($map->zones, ZoneRole::Swept)); // not a flood
    }

    public function test_is_deterministic(): void
    {
        $zones = [$this->zone(25020, 0.6, true), $this->zone(24980, 0.6, false)];

        $a = (new LiquidityMapBuilder)->build($zones, 25000.0);
        $b = (new LiquidityMapBuilder)->build($zones, 25000.0);

        $this->assertSame(
            array_map(static fn ($z) => $z->price.':'.$z->role->value, $a->zones),
            array_map(static fn ($z) => $z->price.':'.$z->role->value, $b->zones),
        );
    }
}
