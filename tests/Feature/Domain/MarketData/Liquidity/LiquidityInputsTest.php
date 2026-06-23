<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use App\Domain\Trades\Enums\Market;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityInputsTest extends TestCase
{
    use LiquidityFixtures;

    private function builder(): LiquidityInputsBuilder
    {
        return new LiquidityInputsBuilder;
    }

    /** @return array{0: array, 1: \Carbon\CarbonImmutable} */
    private function candlesAndAsOf(): array
    {
        $candles = $this->twoDayCandles();

        return [$candles, $candles[count($candles) - 1]->timestamp];
    }

    private function prices(array $candidates): array
    {
        return array_map(static fn ($c) => $c->price, $candidates);
    }

    public function test_price_only_instrument_extracts_price_levels_without_a_chain(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $inputs = $this->builder()->build($candles, null, $profile, $asOf);

        $this->assertSame(24950.0, $inputs->currentPrice);
        $this->assertFalse($inputs->hasChainCandidates());

        $this->assertSame(25010.0, $inputs->forSource(LiquiditySourceType::PrevDayHigh)[0]->price);
        $this->assertSame(24890.0, $inputs->forSource(LiquiditySourceType::PrevDayLow)[0]->price);
        $this->assertSame(25060.0, $inputs->forSource(LiquiditySourceType::SessionHigh)[0]->price);
        $this->assertSame(24850.0, $inputs->forSource(LiquiditySourceType::SessionLow)[0]->price);

        $this->assertContains(25060.0, $this->prices($inputs->forSource(LiquiditySourceType::SwingHigh)));
        $this->assertContains(24850.0, $this->prices($inputs->forSource(LiquiditySourceType::SwingLow)));

        $this->assertSame([24900.0, 25000.0], $this->prices($inputs->forSource(LiquiditySourceType::RoundNumber)));
    }

    public function test_option_chain_instrument_adds_oi_candidates(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $inputs = $this->builder()->build($candles, $this->chainSnapshot(), $profile, $asOf);

        $this->assertTrue($inputs->hasChainCandidates());
        $this->assertSame([25000.0, 25100.0], $this->prices($inputs->forSource(LiquiditySourceType::OiCallWall)));
        $this->assertSame([24800.0], $this->prices($inputs->forSource(LiquiditySourceType::OiPutWall)));
    }

    public function test_missing_chain_returns_price_candidates_only(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $without = $this->builder()->build($candles, null, $profile, $asOf);
        $with = $this->builder()->build($candles, $this->chainSnapshot(), $profile, $asOf);

        $this->assertFalse($without->hasChainCandidates());
        $this->assertTrue($with->hasChainCandidates());
        // The price candidates are identical whether or not a chain is present.
        $this->assertSame(
            $without->count(),
            $with->count() - count($with->forSource(LiquiditySourceType::OiCallWall))
                - count($with->forSource(LiquiditySourceType::OiPutWall))
                - count($with->forSource(LiquiditySourceType::OiMigrationZone)),
        );
    }

    public function test_migration_present_yields_a_migration_zone(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $inputs = $this->builder()->build($candles, $this->chainSnapshot(withMigration: true), $profile, $asOf);

        $migrations = $inputs->forSource(LiquiditySourceType::OiMigrationZone);
        $this->assertCount(1, $migrations);
        $this->assertSame(25000.0, $migrations[0]->price);       // the strike the wall moved TO
        $this->assertSame(-100.0, $migrations[0]->metadata['shift']);
    }

    public function test_migration_absent_yields_no_migration_zone_but_keeps_walls(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $inputs = $this->builder()->build($candles, $this->chainSnapshot(withMigration: false), $profile, $asOf);

        $this->assertCount(0, $inputs->forSource(LiquiditySourceType::OiMigrationZone));
        $this->assertCount(2, $inputs->forSource(LiquiditySourceType::OiCallWall)); // walls unaffected
    }

    public function test_ordering_is_deterministic(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        $profile = $this->sampleProfile(swingLookback: 2);

        $a = $this->builder()->build($candles, $this->chainSnapshot(), $profile, $asOf);
        $b = $this->builder()->build($candles, $this->chainSnapshot(), $profile, $asOf);

        $seq = static fn ($inputs) => array_map(static fn ($c) => $c->source->value.'@'.$c->price, $inputs->candidates);

        $this->assertSame($seq($a), $seq($b));
    }

    public function test_instrument_agnostic_across_profiles(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();

        $nifty = $this->builder()->build($candles, null, $this->sampleProfile('NIFTY', swingLookback: 2, roundStep: 100.0), $asOf);
        $gas = $this->builder()->build($candles, null, $this->sampleProfile('NATURALGAS', swingLookback: 2, roundStep: 10.0, market: Market::MCX, assetClass: 'commodity_fut'), $asOf);

        // Same price-structure levels regardless of instrument (scale-free).
        $this->assertSame(
            $this->prices($nifty->forSource(LiquiditySourceType::SessionHigh)),
            $this->prices($gas->forSource(LiquiditySourceType::SessionHigh)),
        );
        // A finer round grid yields more round-number candidates — profile-driven, not hard-coded.
        $this->assertGreaterThan(
            count($nifty->forSource(LiquiditySourceType::RoundNumber)),
            count($gas->forSource(LiquiditySourceType::RoundNumber)),
        );
    }

    public function test_disabled_source_emits_no_candidates(): void
    {
        [$candles, $asOf] = $this->candlesAndAsOf();
        // Enable everything except round numbers.
        $sources = array_values(array_filter(
            LiquiditySourceType::phase1Defaults(),
            static fn ($s) => $s !== LiquiditySourceType::RoundNumber,
        ));
        $profile = $this->sampleProfile(swingLookback: 2, enabledSources: $sources);

        $inputs = $this->builder()->build($candles, null, $profile, $asOf);

        $this->assertCount(0, $inputs->forSource(LiquiditySourceType::RoundNumber));
        $this->assertNotCount(0, $inputs->forSource(LiquiditySourceType::SessionHigh));
    }
}
