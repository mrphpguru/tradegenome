<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Builders\BarrierBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityEventBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityMapBuilder;
use App\Domain\MarketData\Liquidity\Builders\MarketContextBuilder;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\Detectors\OiCallWallDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiMigrationZoneDetector;
use App\Domain\MarketData\Liquidity\Detectors\OiPutWallDetector;
use App\Domain\MarketData\Liquidity\Detectors\PrevDayHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\PrevDayLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\RoundNumberDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingLowDetector;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;
use App\Domain\MarketData\Liquidity\Services\LiquidityConfluenceMerger;
use App\Domain\MarketData\Liquidity\Services\LiquidityEngine;
use App\Domain\MarketData\Liquidity\Services\LiquidityFreshnessCalculator;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use App\Domain\MarketData\Liquidity\Services\LiquidityProfileRegistry;
use App\Domain\MarketData\Liquidity\Services\LiquidityScorer;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityEngineTest extends TestCase
{
    use LiquidityFixtures;

    private function makeEngine(array $seedCandles = [], ?ChainLiquiditySnapshot $chain = null): LiquidityEngine
    {
        $chains = new class($chain) implements ChainSnapshotProvider
        {
            public function __construct(private ?ChainLiquiditySnapshot $c) {}

            public function forInstrument(string $symbol, ?CarbonImmutable $asOf = null): ?ChainLiquiditySnapshot
            {
                return $this->c;
            }
        };

        return new LiquidityEngine(
            new FakeMarketDataProvider($seedCandles),
            new LiquidityProfileRegistry,
            $chains,
            new LiquidityInputsBuilder,
            [new PrevDayHighDetector, new PrevDayLowDetector, new SessionHighDetector, new SessionLowDetector, new SwingHighDetector, new SwingLowDetector, new RoundNumberDetector],
            [new OiCallWallDetector, new OiPutWallDetector, new OiMigrationZoneDetector],
            new LiquidityConfluenceMerger,
            new LiquidityFreshnessCalculator,
            new LiquidityScorer,
            new BarrierBuilder,
            new LiquidityMapBuilder,
            new MarketContextBuilder,
            new LiquidityEventBuilder,
        );
    }

    private function asOf(array $candles): CarbonImmutable
    {
        return $candles[count($candles) - 1]->timestamp;
    }

    public function test_nifty_with_chain_produces_a_full_result(): void
    {
        $candles = $this->twoDayCandles();
        $profile = (new LiquidityProfileRegistry)->for('NIFTY');

        $result = $this->makeEngine()->analyzeFromInputs($candles, $this->chainSnapshot(), $profile, $this->asOf($candles));

        $this->assertTrue($result->hasData());
        $this->assertSame('NIFTY', $result->instrument);
        $this->assertSame('le-1', $result->engineVersion);
        $this->assertNotEmpty($result->zones);
        $this->assertNotNull($result->marketContext);
        $this->assertNotNull($result->nextEvent);

        // The chain produced OI zones too.
        $hasOi = array_filter($result->zones, static fn ($z) => $z->source === LiquidityCategory::Derivative);
        $this->assertNotEmpty($hasOi);
    }

    public function test_natural_gas_is_price_only_without_a_chain(): void
    {
        $candles = $this->twoDayCandles();
        $profile = (new LiquidityProfileRegistry)->for('NATURALGAS');

        $result = $this->makeEngine()->analyzeFromInputs($candles, null, $profile, $this->asOf($candles));

        $this->assertSame('NATURALGAS', $result->instrument);
        $this->assertTrue($result->hasData());
        $this->assertNotEmpty($result->zones);
        $oi = array_filter($result->zones, static fn ($z) => $z->source === LiquidityCategory::Derivative);
        $this->assertEmpty($oi); // no chain → no OI zones
    }

    public function test_no_chain_yields_no_oi_zones(): void
    {
        $candles = $this->twoDayCandles();
        $profile = (new LiquidityProfileRegistry)->for('NIFTY');

        $result = $this->makeEngine()->analyzeFromInputs($candles, null, $profile, $this->asOf($candles));

        $oi = array_filter($result->zones, static fn ($z) => $z->source === LiquidityCategory::Derivative);
        $this->assertEmpty($oi);
    }

    public function test_no_liquidity_returns_honest_empty_structures(): void
    {
        $candles = $this->twoDayCandles();
        // Every source disabled → detectors yield nothing.
        $profile = $this->sampleProfile(enabledSources: []);

        $result = $this->makeEngine()->analyzeFromInputs($candles, $this->chainSnapshot(), $profile, $this->asOf($candles));

        $this->assertTrue($result->hasData());                 // we have candles — not degraded
        $this->assertSame([], $result->zones);
        $this->assertFalse($result->barrierAbove->hasZone());
        $this->assertFalse($result->barrierBelow->hasZone());
        $this->assertSame([], $result->map->zones);
        $this->assertSame('In open space', $result->marketContext->label);
        $this->assertSame(LiquidityEventKind::Vacuum, $result->nextEvent->kind);
    }

    public function test_missing_candles_degrades_honestly(): void
    {
        $profile = (new LiquidityProfileRegistry)->for('NIFTY');

        $result = $this->makeEngine()->analyzeFromInputs([], null, $profile, CarbonImmutable::now());

        $this->assertFalse($result->hasData());
        $this->assertSame('NO_PRICE_DATA', $result->reason);
        $this->assertFalse($result->barrierAbove->hasZone());
        $this->assertSame([], $result->map->zones);
        $this->assertNull($result->nextEvent);
    }

    public function test_execution_is_deterministic(): void
    {
        $candles = $this->twoDayCandles();
        $profile = (new LiquidityProfileRegistry)->for('NIFTY');
        $chain = $this->chainSnapshot();

        $a = $this->makeEngine()->analyzeFromInputs($candles, $chain, $profile, $this->asOf($candles));
        $b = $this->makeEngine()->analyzeFromInputs($candles, $chain, $profile, $this->asOf($candles));

        $fingerprint = static fn ($r) => [
            'zones' => array_map(static fn ($z) => $z->id.':'.$z->strength.':'.$z->role->value, $r->zones),
            'event' => $r->nextEvent?->kind->value,
            'context' => $r->marketContext?->label,
        ];

        $this->assertSame($fingerprint($a), $fingerprint($b));
    }

    public function test_instrument_path_fetches_through_the_provider(): void
    {
        $candles = $this->twoDayCandles();

        // analyze() pulls candles from the provider + chain from the seam, then orchestrates.
        $result = $this->makeEngine($candles, $this->chainSnapshot())->analyze('NIFTY', $this->asOf($candles));

        $this->assertTrue($result->hasData());
        $this->assertSame('NIFTY', $result->instrument);
        $this->assertNotEmpty($result->zones);
    }
}
