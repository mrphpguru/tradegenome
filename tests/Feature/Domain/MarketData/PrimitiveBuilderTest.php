<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\MarketData\Services\BandResolver;
use App\Domain\MarketData\Services\PrimitiveBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrimitiveBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function builder(): PrimitiveBuilder
    {
        return new PrimitiveBuilder(new BandResolver);
    }

    /**
     * @param  array<int|string, array{0: int, 1: int}>  $strikes  strike => [ce_oi, pe_oi]
     */
    private function capture(string $underlying, float $spot, array $strikes, ?CarbonImmutable $at = null): OptionChainCapture
    {
        $at ??= CarbonImmutable::parse('2026-06-12 10:00:00', 'Asia/Kolkata');

        $cap = OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => $at->addDays(4)->toDateString(),
            'captured_at' => $at, 'future_ref' => $spot, 'future_oi' => 0, 'atm_strike' => $spot,
            'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);

        foreach ($strikes as $strike => [$ce, $pe]) {
            OptionChainStrike::create([
                'capture_id' => $cap->id, 'strike' => (float) $strike,
                'ce_oi' => $ce, 'ce_ltp' => 0, 'ce_volume' => 0,
                'pe_oi' => $pe, 'pe_ltp' => 0, 'pe_volume' => 0,
            ]);
        }

        return $cap->load('strikes');
    }

    /** A NIFTY-like dense grid with a clean callWall above and putWall below spot. */
    private function denseNiftyStrikes(): array
    {
        $strikes = [];
        for ($k = 23000; $k <= 24400; $k += 50) {
            $strikes[$k] = [200, 200];          // smeared background OI
        }
        $strikes[24000] = [9000, 100];          // dominant call wall (resistance, above 23686)
        $strikes[23950] = [3000, 100];          // adjacent twin → exercises top-2
        $strikes[23400] = [100, 9000];          // dominant put wall (support, below)
        $strikes[23450] = [100, 3000];

        return $strikes;
    }

    public function test_resolves_directional_band_relative_walls_and_spot_position(): void
    {
        $p = $this->builder()->build($this->capture('NIFTY', 23686, $this->denseNiftyStrikes()));

        $this->assertSame(24000.0, $p->callWall);
        $this->assertSame(23400.0, $p->putWall);
        $this->assertSame(600.0, $p->gap);
        $this->assertEqualsWithDelta(0.0253, $p->gapMoneyness, 0.0005);
        $this->assertEqualsWithDelta((23686 - 23400) / 600, $p->spotPos, 0.0001);
        $this->assertFalse($p->spotOutOfBand);
        $this->assertNotNull($p->clarity);
        $this->assertSame('target', $p->bandReason);          // dense grid → moneyness target governs
        $this->assertSame('pl-v2.0', $p->primitivesVersion);
        $this->assertSame('bc-2026-06-25.0', $p->bandConfigVersion);
    }

    public function test_gap_zero_collapse_returns_null_spot_pos_not_divide_by_zero(): void
    {
        // CE and PE both peak on the ATM strike → callWall == putWall → gap 0.
        $strikes = [
            90 => [10, 10], 95 => [20, 50], 100 => [9000, 9000], 105 => [50, 20], 110 => [10, 10],
        ];

        $p = $this->builder()->build($this->capture('NIFTY', 100, $strikes));

        $this->assertSame(100.0, $p->callWall);
        $this->assertSame(100.0, $p->putWall);
        $this->assertSame(0.0, $p->gap);
        $this->assertNull($p->spotPos);
        $this->assertSame('gap_zero', $p->reason('spot_pos'));
    }

    public function test_sparse_commodity_grid_widens_band_by_strike_count_floor(): void
    {
        // NATURALGAS: 5-pt grid, min_side 6 → the §7 floor governs, band widens past m·spot.
        $strikes = [];
        for ($k = 250; $k <= 330; $k += 5) {
            $strikes[$k] = [100, 100];
        }
        $strikes[305] = [4000, 50];   // call wall above 291.6
        $strikes[280] = [50, 4000];   // put wall below

        $p = $this->builder()->build($this->capture('NATURALGAS', 291.6, $strikes));

        $this->assertSame('floor', $p->bandReason);
        $this->assertSame(305.0, $p->callWall);
        $this->assertSame(280.0, $p->putWall);
        $this->assertGreaterThanOrEqual(6, $p->bandPutStrikes);
    }

    public function test_dead_band_yields_null_clarity_and_null_walls(): void
    {
        $strikes = [90 => [0, 0], 95 => [0, 0], 100 => [0, 0], 105 => [0, 0], 110 => [0, 0]];

        $p = $this->builder()->build($this->capture('NIFTY', 100, $strikes));

        $this->assertNull($p->callWall);
        $this->assertNull($p->putWall);
        $this->assertNull($p->clarity);
        $this->assertSame('band_oi_zero', $p->reason('clarity'));
        $this->assertNull($p->gap);
    }

    public function test_defending_detected_against_frozen_open_baseline(): void
    {
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');

        // Open: put wall OI 2400 at 23400. Now: 6000 (+150% → defending vs θ 0.15). Kept
        // above the 23450 twin (3000) so 23400 stays the put wall on both captures.
        $openStrikes = $this->denseNiftyStrikes();
        $openStrikes[23400] = [100, 2400];
        $open = $this->capture('NIFTY', 23686, $openStrikes, $day->setTime(9, 15));

        OptionChainDailyBaseline::create([
            'instrument' => 'NIFTY', 'trade_date' => $day->toDateString(), 'capture_id' => $open->id,
            'opening_spot' => 23686, 'opening_atm' => 23700, 'opening_pcr' => 1.1, 'captured_at' => $day->setTime(9, 15),
        ]);

        $nowStrikes = $this->denseNiftyStrikes();
        $nowStrikes[23400] = [100, 6000];
        $now = $this->capture('NIFTY', 23686, $nowStrikes, $day->setTime(12, 0));

        $baseline = OptionChainDailyBaseline::with('capture.strikes')->first();
        $p = $this->builder()->build($now, $baseline);

        $this->assertSame('defending', $p->putWallIntent);
        $this->assertEqualsWithDelta(1.5, $p->putWallDeltaOiRel, 0.0001);
        $this->assertTrue($p->baselinePresent);
    }

    public function test_no_baseline_leaves_intent_null_with_reason(): void
    {
        $p = $this->builder()->build($this->capture('NIFTY', 23686, $this->denseNiftyStrikes()));

        $this->assertNull($p->putWallIntent);
        $this->assertNull($p->callWallIntent);
        $this->assertFalse($p->baselinePresent);
        $this->assertSame('no_baseline', $p->reason('intent'));
        $this->assertSame('insufficient_history', $p->reason('gap_percentile'));
    }

    public function test_is_deterministic_for_a_given_capture(): void
    {
        $cap = $this->capture('NIFTY', 23686, $this->denseNiftyStrikes());

        $a = $this->builder()->build($cap)->toArray();
        $b = $this->builder()->build($cap)->toArray();

        $this->assertSame($a, $b);
    }
}
