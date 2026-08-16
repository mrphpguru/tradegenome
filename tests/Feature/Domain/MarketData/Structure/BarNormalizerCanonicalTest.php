<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * Structure reads the canonical bar store, and derives every higher timeframe from the stored
 * m1 grain.
 *
 * The retired `market_candles` is not a fallback: a series canonical does not hold must come back
 * EMPTY, because the alternative — quietly serving a frozen store — is how a chart and a backtest
 * end up disagreeing about what the market did.
 */
class BarNormalizerCanonicalTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private BarNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->normalizer = $this->app->make(BarNormalizer::class);
    }

    /** The stored grain passes through untouched, in the contract the engine expects. */
    public function test_m1_is_read_straight_from_the_canonical_store(): void
    {
        $this->seedBars(5);

        $bars = $this->normalizer->load('NIFTY', 'm1');

        $this->assertCount(5, $bars);
        $this->assertSame(['index', 'ts', 'open', 'high', 'low', 'close'], array_keys($bars[0]));
        $this->assertSame(0, $bars[0]['index']);
        $this->assertSame(4, $bars[4]['index'], 'index must be a contiguous ordinal — fact ids hash on it');
        $this->assertSame('2026-08-13 04:00:00', $bars[0]['ts']);
        $this->assertIsFloat($bars[0]['close']);
    }

    /** m5 is DERIVED from m1: 15 minutes of source become 3 bars with correct OHLC. */
    public function test_a_higher_timeframe_is_derived_from_the_m1_grain(): void
    {
        $this->seedBars(15);

        $bars = $this->normalizer->load('NIFTY', 'm5');

        $this->assertCount(3, $bars);

        // First m5 bar spans source minutes 0-4: open of the first, close of the fifth,
        // high/low the extremes across the group.
        $this->assertSame(100.0, $bars[0]['open']);
        $this->assertSame(104.5, $bars[0]['close']);
        $this->assertSame(105.0, $bars[0]['high']);
        $this->assertSame(99.0, $bars[0]['low']);
        $this->assertSame('2026-08-13 04:00:00', $bars[0]['ts'], 'a derived bar is stamped at its first source minute');
        $this->assertSame('2026-08-13 04:05:00', $bars[1]['ts']);
    }

    /** No higher-timeframe rows are written back — a derived series is a projection, not a copy. */
    public function test_derivation_writes_nothing(): void
    {
        $this->seedBars(15);

        $this->normalizer->load('NIFTY', 'm15');

        $this->assertSame(15, DB::table('instrument_bars')->count(), 'derivation must not persist bars');
        $this->assertSame(0, DB::table('instrument_bars')->where('granularity', '!=', 'm1')->count());
    }

    /** loadRecent returns the tail, counted in bars of the REQUESTED timeframe. */
    public function test_load_recent_returns_the_tail_of_the_requested_timeframe(): void
    {
        $this->seedBars(30);

        $bars = $this->normalizer->loadRecent('NIFTY', 'm5', 2);

        $this->assertCount(2, $bars);
        $this->assertSame(0, $bars[0]['index'], 'the window is re-indexed from zero');
        // 30 source minutes = 6 m5 bars; the last two start at minute 20 and 25.
        $this->assertSame('2026-08-13 04:25:00', $bars[1]['ts']);
    }

    /** Timestamps stay UTC, so Structure and PointInTimeMarketData agree on which bar is which. */
    public function test_timestamps_are_canonical_utc(): void
    {
        $this->seedBars(1);

        $bars = $this->normalizer->load('NIFTY', 'm1');

        // Stored 04:00 UTC. An IST conversion would read 09:30 and silently shift every fact.
        $this->assertSame('2026-08-13 04:00:00', $bars[0]['ts']);
    }

    /** An unknown symbol is empty, not an error and not a guess. */
    public function test_an_unresolvable_symbol_returns_empty(): void
    {
        $this->seedBars(5);

        $this->assertSame([], $this->normalizer->load('NOT_A_SYMBOL', 'm1'));
        $this->assertSame([], $this->normalizer->loadRecent('NOT_A_SYMBOL', 'm5', 10));
        $this->assertNull($this->normalizer->latestClose('NOT_A_SYMBOL'));
    }

    /** A symbol with no canonical bars is empty — the retired store is never consulted. */
    public function test_a_symbol_without_canonical_bars_returns_empty(): void
    {
        $this->seedCanonicalInstrument('NIFTY');

        $this->assertSame([], $this->normalizer->load('NIFTY', 'm1'));
        $this->assertNull($this->normalizer->latestClose('NIFTY'));
    }

    /** The retired table is not read even when it holds data for the same symbol. */
    public function test_the_retired_store_is_never_used_as_a_fallback(): void
    {
        $this->seedCanonicalInstrument('NIFTY');

        if (! Schema::hasTable('market_candles')) {
            $this->markTestSkipped('legacy table absent in this schema');
        }

        DB::table('market_candles')->insert([
            'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'granularity' => 'm1',
            'ts' => '2026-08-13 04:00:00', 'source' => 'smartapi_historical',
            'open' => 999, 'high' => 999, 'low' => 999, 'close' => 999,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame([], $this->normalizer->load('NIFTY', 'm1'), 'canonical was empty — the answer is empty');
    }

    /** latestClose reads the newest canonical minute. */
    public function test_latest_close_comes_from_the_newest_canonical_bar(): void
    {
        $this->seedBars(10);

        $this->assertSame(109.5, $this->normalizer->latestClose('NIFTY'));
    }

    /** A zone touch is answered at the m1 grain, after the given instant only. */
    public function test_touched_since_detects_a_visit_after_the_instant(): void
    {
        $this->seedBars(10);

        // Bars run 99.0..109.0; a band around 105 is traded through during the window.
        $this->assertTrue($this->normalizer->touchedSince('NIFTY', '2026-08-13 04:00:00', 104.0, 106.0));

        // Nothing trades above 109 at any point.
        $this->assertFalse($this->normalizer->touchedSince('NIFTY', '2026-08-13 04:00:00', 200.0, 300.0));

        // Same band, but only bars after the last minute are considered.
        $this->assertFalse($this->normalizer->touchedSince('NIFTY', '2026-08-13 09:00:00', 104.0, 106.0));
    }

    /** Deterministic: the same window twice yields identical output. */
    public function test_the_same_window_is_deterministic(): void
    {
        $this->seedBars(20);

        $this->assertSame(
            $this->normalizer->load('NIFTY', 'm5'),
            $this->normalizer->load('NIFTY', 'm5'),
        );
    }

    /** $n one-minute canonical bars from 04:00 UTC: close rises 0.5/min, high/low straddle it. */
    private function seedBars(int $n): void
    {
        $id = $this->seedCanonicalInstrument('NIFTY')->id;
        $base = CarbonImmutable::parse('2026-08-13 04:00:00', 'UTC');

        for ($i = 0; $i < $n; $i++) {
            $open = 100.0 + $i;
            DB::table('instrument_bars')->insert([
                'instrument_id' => $id,
                'granularity' => 'm1',
                'ts_utc' => $base->addMinutes($i)->format('Y-m-d H:i:s'),
                'open' => $open,
                'high' => $open + 1.0,
                'low' => $open - 1.0,
                'close' => $open + 0.5,
                'volume' => 10 + $i,
                'provider' => 'smartapi',
                'grade' => 0,
                'revision' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
