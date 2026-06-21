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
        $map = (new LiquidityMapBuilder)->build([], 25000.0);

        $this->assertSame([], $map->zones);
    }

    public function test_consumed_zones_become_swept(): void
    {
        $map = (new LiquidityMapBuilder)->build([$this->zone(24950, 0.7, false, consumed: true)], 25000.0);

        $this->assertSame([24950.0], $this->pricesWithRole($map->zones, ZoneRole::Swept));
    }

    public function test_nearest_above_and_below_are_tagged(): void
    {
        $zones = [$this->zone(25020, 0.6, true), $this->zone(25080, 0.9, true), $this->zone(24980, 0.6, false)];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);
        $nearest = $this->pricesWithRole($map->zones, ZoneRole::Nearest);

        $this->assertContains(25020.0, $nearest); // nearest above
        $this->assertContains(24980.0, $nearest); // nearest below
    }

    public function test_major_is_distinct_from_nearest_and_latent_is_hidden(): void
    {
        // nearest above (25020), nearest below (24980), + 4 farther live zones.
        $zones = [
            $this->zone(25020, 0.50, true),  // nearest above
            $this->zone(24980, 0.50, false), // nearest below
            $this->zone(25200, 0.95, true),
            $this->zone(25300, 0.90, true),
            $this->zone(25400, 0.85, true),
            $this->zone(25500, 0.80, true),  // weakest of the far four → Latent, hidden
        ];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);

        $major = $this->pricesWithRole($map->zones, ZoneRole::Major);
        $nearest = $this->pricesWithRole($map->zones, ZoneRole::Nearest);
        sort($major);

        $this->assertSame([25200.0, 25300.0, 25400.0], $major); // top 3 by strength
        $this->assertNotContains(25500.0, array_map(static fn ($z) => $z->price, $map->zones)); // Latent excluded
        $this->assertSame([], array_intersect($major, $nearest)); // Major != Nearest
    }

    public function test_price_above_all_zones_has_no_nearest_above(): void
    {
        $zones = [$this->zone(24900, 0.7, false), $this->zone(24800, 0.6, false)];

        $map = (new LiquidityMapBuilder)->build($zones, 25000.0);
        $nearest = $this->pricesWithRole($map->zones, ZoneRole::Nearest);

        $this->assertSame([24900.0], $nearest); // only a nearest-below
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
