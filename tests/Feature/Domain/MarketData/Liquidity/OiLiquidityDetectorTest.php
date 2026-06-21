<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Detectors\OiCallWallDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiMigrationZoneDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiPutWallDetector;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class OiLiquidityDetectorTest extends TestCase
{
    use LiquidityFixtures;

    private function inputs(?ChainLiquiditySnapshot $chain, ?array $enabledSources = null): LiquidityInputs
    {
        $candles = $this->twoDayCandles();
        $profile = $this->sampleProfile(swingLookback: 2, enabledSources: $enabledSources);

        return (new LiquidityInputsBuilder)->build($candles, $chain, $profile, $candles[count($candles) - 1]->timestamp);
    }

    public function test_call_wall_detection(): void
    {
        $zones = (new OiCallWallDetector)->detect($this->inputs($this->chainSnapshot()));

        $this->assertCount(2, $zones);
        $this->assertSame(LiquiditySourceType::OiCallWall, $zones[0]->type);
        $this->assertSame(LiquidityCategory::Derivative, $zones[0]->source);
        $this->assertSame([25000.0, 25100.0], array_map(static fn ($z) => $z->price, $zones));
        $this->assertSame(ZoneDirection::Above, $zones[0]->direction);   // 25000 > 24950
        $this->assertSame(1_200_000, $zones[0]->metadata['oi']);          // raw OI preserved
    }

    public function test_put_wall_detection(): void
    {
        $zones = (new OiPutWallDetector)->detect($this->inputs($this->chainSnapshot()));

        $this->assertCount(1, $zones);
        $this->assertSame(24800.0, $zones[0]->price);
        $this->assertSame(ZoneDirection::Below, $zones[0]->direction);   // 24800 < 24950
        $this->assertSame(1_000_000, $zones[0]->metadata['oi']);
    }

    public function test_migration_detection_preserves_raw_facts_in_metadata(): void
    {
        $zones = (new OiMigrationZoneDetector)->detect($this->inputs($this->chainSnapshot(withMigration: true)));

        $this->assertCount(1, $zones);
        $zone = $zones[0];

        $this->assertSame(25000.0, $zone->price);                        // destination strike
        $this->assertSame(25100.0, $zone->metadata['originStrike']);
        $this->assertSame(25000.0, $zone->metadata['destinationStrike']);
        $this->assertSame('down', $zone->metadata['migrationDirection']); // factual geometry, not interpretation
        $this->assertSame('CE', $zone->metadata['side']);
        $this->assertSame(-100.0, $zone->metadata['shift']);
    }

    public function test_missing_chain_degrades_to_no_zones(): void
    {
        $inputs = $this->inputs(null); // no chain

        $this->assertSame([], (new OiCallWallDetector)->detect($inputs));
        $this->assertSame([], (new OiPutWallDetector)->detect($inputs));
        $this->assertSame([], (new OiMigrationZoneDetector)->detect($inputs));
    }

    public function test_disabled_source_yields_no_zones(): void
    {
        $sources = array_values(array_filter(
            LiquiditySourceType::phase1Defaults(),
            static fn ($s) => $s !== LiquiditySourceType::OiCallWall,
        ));

        $zones = (new OiCallWallDetector)->detect($this->inputs($this->chainSnapshot(), $sources));

        $this->assertSame([], $zones);
    }

    public function test_output_is_deterministic(): void
    {
        $inputs = $this->inputs($this->chainSnapshot());

        $a = (new OiCallWallDetector)->detect($inputs);
        $b = (new OiCallWallDetector)->detect($inputs);

        $key = static fn ($zones) => array_map(static fn ($z) => $z->id.'@'.$z->price, $zones);
        $this->assertSame($key($a), $key($b));
    }

    public function test_migration_zone_is_unscored_and_uninterpreted(): void
    {
        $zone = (new OiMigrationZoneDetector)->detect($this->inputs($this->chainSnapshot()))[0];

        // The migration is recorded, never scored or interpreted at this step.
        $this->assertSame(0.0, $zone->strength);
        $this->assertSame(0.0, $zone->confidence);
        $this->assertSame(0.0, $zone->freshnessScore);
        $this->assertSame(ZoneRole::Latent, $zone->role);
        $this->assertSame([LiquiditySourceType::OiMigrationZone], $zone->contributingSources);
    }
}
