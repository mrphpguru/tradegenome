<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * PD-1 · TG-PS-001 · Price Position. The unconditional answer: nearest OPEN Demand (bullish, at/below
 * spot) and nearest OPEN Supply (bearish, at/above spot), across the structure/decision timeframes.
 */
class PricePositionTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    /** Spot comes from the newest CANONICAL minute — one m1 bar is all the read model needs. */
    private function candle(float $close): void
    {
        $id = $this->seedCanonicalInstrument('TPOS')->id;

        DB::table('instrument_bars')->insert([
            'instrument_id' => $id, 'granularity' => 'm1',
            'ts_utc' => CarbonImmutable::parse('2026-07-22 06:00:00')->format('Y-m-d H:i:s'),
            'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => 0, 'provider' => 'test', 'grade' => 0, 'revision' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function zone(string $factId, string $type, float $bottom, float $top, string $direction, string $tf = 'm15', ?string $closedBy = null): void
    {
        StructureFact::create([
            'fact_id' => $factId, 'fact_type' => $type, 'symbol' => 'TPOS', 'timeframe' => $tf,
            'formed_at_index' => 1, 'formed_at_ts' => CarbonImmutable::parse('2026-07-22 05:00:00'),
            'confirmed_at_index' => 1, 'direction' => $direction,
            'price_ref' => ['shape' => 'zone', 'values' => ['top' => $top, 'bottom' => $bottom]],
            'attributes' => [], 'layer' => 2, 'detector' => 'test', 'detector_version' => 'v1',
            'params_version' => 'v1', 'schema_version' => 'v1',
        ]);
        if ($closedBy !== null) {
            StructureFact::create([
                'fact_id' => $factId.'-close', 'fact_type' => $closedBy, 'symbol' => 'TPOS', 'timeframe' => $tf,
                'formed_at_index' => 2, 'formed_at_ts' => CarbonImmutable::parse('2026-07-22 05:30:00'),
                'confirmed_at_index' => 2, 'direction' => $direction,
                'price_ref' => ['shape' => 'level', 'values' => ['price' => $bottom]], 'attributes' => [],
                'layer' => 2, 'detector' => 'test', 'detector_version' => 'v1', 'params_version' => 'v1',
                'schema_version' => 'v1', 'lifecycle_of' => $factId,
            ]);
        }
    }

    public function test_picks_nearest_open_demand_below_and_supply_above(): void
    {
        $this->candle(100.0);
        $this->zone('d-near', 'imbalance.fvg', 96.0, 98.0, 'bullish');       // demand, 2 below (nearest)
        $this->zone('d-far', 'orderflow.order_block', 90.0, 92.0, 'bullish'); // demand, 8 below
        $this->zone('s-near', 'imbalance.fvg', 103.0, 104.0, 'bearish');      // supply, 3 above (nearest)
        $this->zone('s-far', 'orderflow.order_block', 110.0, 112.0, 'bearish'); // supply, 10 above

        $r = app(PriceStructureReadModel::class)->for('TPOS');

        $this->assertSame('100.00', $r->spot);
        $this->assertSame('Bullish FVG', $r->nearestDemand->type);   // direction made explicit
        $this->assertSame('96.00 – 98.00', $r->nearestDemand->range);
        $this->assertSame('2 pts below', $r->nearestDemand->distance);
        $this->assertTrue($r->nearestDemand->closer);                // 2 below vs 3 above → demand closer
        $this->assertSame('Bearish FVG', $r->nearestSupply->type);
        $this->assertSame('103.00 – 104.00', $r->nearestSupply->range);
        $this->assertSame('3 pts above', $r->nearestSupply->distance);
        $this->assertFalse($r->nearestSupply->closer);
    }

    public function test_as_of_reads_the_fact_timestamp_as_ist_not_utc(): void
    {
        $this->candle(100.0);
        $this->zone('d', 'imbalance.fvg', 96.0, 98.0, 'bullish');   // formed_at_ts = 2026-07-22 05:00 (naive IST)

        $r = app(PriceStructureReadModel::class)->for('TPOS');

        // formed_at_ts mirrors the candle ts — naive IST wall-clock. It must be read AS IST, not shifted
        // +5:30 (the old bug rendered this as '22 Jul 10:30', which read as an impossible after-hours time).
        $this->assertSame('22 Jul 05:00', $r->asOf);
    }

    public function test_skips_a_closed_zone_and_walks_to_the_next_open_one(): void
    {
        $this->candle(100.0);
        $this->zone('d-closed', 'imbalance.fvg', 97.0, 99.0, 'bullish', 'h1', 'imbalance.fill'); // nearer but filled
        $this->zone('d-open', 'imbalance.fvg', 94.0, 95.0, 'bullish');                            // open → the answer

        $r = app(PriceStructureReadModel::class)->for('TPOS');

        $this->assertSame('94.00 – 95.00', $r->nearestDemand->range);   // walked past the closed one
    }

    public function test_shows_only_the_page_timeframes_zones(): void
    {
        // Page timeframe is 15m (→ m15). A zone on a different timeframe is not the current answer.
        $this->candle(100.0);
        $this->zone('h1-fvg', 'imbalance.fvg', 96.0, 98.0, 'bullish', 'h1');

        $r = app(PriceStructureReadModel::class)->for('TPOS', 'm15');

        $this->assertNull($r->nearestDemand);
    }

    public function test_price_position_follows_the_page_timeframe(): void
    {
        // Same instrument, two timeframes, different zones — Price Position tracks the selection.
        $this->candle(100.0);
        $this->zone('m15-d', 'imbalance.fvg', 96.0, 98.0, 'bullish', 'm15');
        $this->zone('h1-d', 'orderflow.order_block', 90.0, 92.0, 'bullish', 'h1');

        $m15 = app(PriceStructureReadModel::class)->for('TPOS', 'm15');
        $h1 = app(PriceStructureReadModel::class)->for('TPOS', 'h1');

        $this->assertSame('96.00 – 98.00', $m15->nearestDemand->range);   // the m15 zone
        $this->assertSame('90.00 – 92.00', $h1->nearestDemand->range);    // the h1 zone
    }

    public function test_a_zone_straddling_price_reads_at_price(): void
    {
        $this->candle(100.0);
        $this->zone('d-straddle', 'orderflow.order_block', 99.0, 101.0, 'bullish');

        $r = app(PriceStructureReadModel::class)->for('TPOS');

        $this->assertSame('at price', $r->nearestDemand->distance);
    }

    /** Option A (PD-1 review): spot is the page's canonical capture price, not the candle close. */
    public function test_spot_prefers_the_pinned_capture_price_over_the_candle(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-22 06:00:00'));
        $this->candle(100.0);                 // candle close 100
        $this->zone('d', 'imbalance.fvg', 100.0, 103.0, 'bullish'); // a fact must exist (§8.1)
        OptionChainCapture::create([
            'underlying' => 'TPOS', 'exchange' => 'nse_fo',
            'expiry_date' => CarbonImmutable::now()->addDays(7)->toDateString(),
            'captured_at' => CarbonImmutable::now()->subMinutes(2),
            'future_ref' => 105.0, 'atm_strike' => 105, 'leg_count' => 2,
            'status' => 'ok', 'source' => 'kotak',
        ]);

        $r = app(PriceStructureReadModel::class)->for('TPOS');

        $this->assertSame('105.00', $r->spot);   // capture future_ref, not candle close 100.00
    }
}
