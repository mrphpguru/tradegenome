<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Readers\CandleReader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 3 Slice 1 — the research read path now resolves canonical identity and reads
 * `instrument_bars`.
 *
 * The interesting cases are the two stores disagreeing about what a series IS: legacy keyed on a
 * name plus a convention string, canonical keys on identity.
 */
class CanonicalCandleReaderTest extends TestCase
{
    use RefreshDatabase;

    private int $underlyingId;

    protected function setUp(): void
    {
        parent::setUp();


        $this->underlyingId = DB::table('underlyings')->insertGetId([
            'exchange_segment_id' => 1, 'symbol' => 'CRUDE', 'name' => 'Crude',
            'asset_class' => 'commodity', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** An unqualified name is the cash/index series, read by canonical identity. */
    public function test_it_reads_an_index_series_from_the_canonical_store(): void
    {
        $id = $this->instrument('IDX', 'index', canonicalKey: 'NSE:IDX:INDEX');
        $this->bar($id, '2026-08-06 09:15:00', close: 100.0, oi: null);
        $this->bar($id, '2026-08-06 09:16:00', close: 101.0, oi: null);

        $series = $this->read('IDX', expiry: null);

        $this->assertCount(2, $series->points);
        $this->assertSame(100.0, $series->points[0]->close);
        $this->assertSame('2026-08-06 09:15:00', $series->points[0]->ts->format('Y-m-d H:i:s'));
    }

    /** A dated contract resolves to that contract and nothing else. */
    public function test_it_reads_one_dated_contract(): void
    {
        $aug = $this->instrument('CRUDE19AUG26FUT', 'future', expiry: '2026-08-19');
        $sep = $this->instrument('CRUDE21SEP26FUT', 'future', expiry: '2026-09-21');

        $this->bar($aug, '2026-08-06 09:15:00', close: 6100.0);
        $this->bar($sep, '2026-08-06 09:15:00', close: 6200.0);

        $series = $this->read('CRUDE', expiry: '2026-08-19');

        $this->assertCount(1, $series->points);
        $this->assertSame(6100.0, $series->points[0]->close, 'the September contract must not leak in');
    }

    /**
     * The point-in-time property that makes a front series usable for backtesting: each minute
     * comes from the contract that was actually front THEN, not the one that is front now.
     */
    public function test_a_front_series_is_stitched_point_in_time_across_a_roll(): void
    {
        $aug = $this->instrument('CRUDE19AUG26FUT', 'future', expiry: '2026-08-19');
        $sep = $this->instrument('CRUDE21SEP26FUT', 'future', expiry: '2026-09-21');

        // Both contracts trade on both days; only one of them is front on each.
        $this->bar($aug, '2026-08-18 09:15:00', close: 6100.0);
        $this->bar($sep, '2026-08-18 09:15:00', close: 6200.0);
        $this->bar($sep, '2026-08-20 09:15:00', close: 6250.0);

        $series = $this->read('CRUDE', expiry: 'front', to: '2026-09-30 00:00:00');

        $this->assertCount(2, $series->points);
        $this->assertSame(6100.0, $series->points[0]->close, 'before the roll, August is front');
        $this->assertSame(6250.0, $series->points[1]->close, 'after August expires, September is front');
    }

    /** An expired contract's own bars never re-enter the front series. */
    public function test_bars_stamped_after_a_contracts_expiry_are_excluded_from_front(): void
    {
        $aug = $this->instrument('CRUDE19AUG26FUT', 'future', expiry: '2026-08-19');

        $this->bar($aug, '2026-08-18 09:15:00', close: 6100.0);
        $this->bar($aug, '2026-08-25 09:15:00', close: 9999.0);   // stale/erroneous post-expiry print

        $series = $this->read('CRUDE', expiry: 'front', to: '2026-09-30 00:00:00');

        $this->assertCount(1, $series->points);
        $this->assertSame(6100.0, $series->points[0]->close);
    }

    /** Open interest now rides along with the bar, so OI research reads one series. */
    public function test_open_interest_is_projected_with_the_bar(): void
    {
        $id = $this->instrument('CRUDE19AUG26FUT', 'future', expiry: '2026-08-19');
        $this->bar($id, '2026-08-06 09:15:00', close: 6100.0, oi: 4_120_500.0);

        $series = $this->read('CRUDE', expiry: '2026-08-19');

        $this->assertSame(4120500.0, $series->points[0]->oi);
    }

    /** Granularity is part of the series identity — an m5 query must not return m1 bars. */
    public function test_it_filters_by_granularity(): void
    {
        $id = $this->instrument('IDX', 'index', canonicalKey: 'NSE:IDX:INDEX');
        $this->bar($id, '2026-08-06 09:15:00', close: 100.0);

        DB::table('instrument_bars')->insert([
            'instrument_id' => $id, 'granularity' => 'm5', 'ts_utc' => '2026-08-06 09:20:00',
            'open' => 5, 'high' => 5, 'low' => 5, 'close' => 5, 'volume' => 1,
            'open_interest' => null, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $series = $this->read('IDX', expiry: null);   // asks for m1

        $this->assertCount(1, $series->points);
        $this->assertSame(100.0, $series->points[0]->close);
    }

    /** The window is a filter, not a suggestion. */
    public function test_bars_outside_the_window_are_not_returned(): void
    {
        $id = $this->instrument('IDX', 'index', canonicalKey: 'NSE:IDX:INDEX');
        $this->bar($id, '2026-08-06 09:15:00', close: 100.0);
        $this->bar($id, '2026-08-09 09:15:00', close: 200.0);

        $series = $this->read('IDX', expiry: null, to: '2026-08-07 00:00:00');

        $this->assertCount(1, $series->points);
    }

    /** An unknown series is empty, not an error and not someone else's data. */
    public function test_an_unresolvable_instrument_returns_an_empty_series(): void
    {
        $this->assertCount(0, $this->read('NOSUCH', expiry: null)->points);
    }

    private function read(string $instrument, ?string $expiry, string $to = '2026-08-08 00:00:00')
    {
        return app(CandleReader::class)->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $instrument,
            window: new TimeWindow(
                CarbonImmutable::parse('2026-08-01 00:00:00', 'UTC'),
                CarbonImmutable::parse($to, 'UTC'),
                Granularity::M1,
            ),
            source: null,
            contractExpiry: $expiry,
        ));
    }

    private function instrument(string $symbol, string $kind, ?string $expiry = null, ?string $canonicalKey = null): int
    {
        return DB::table('instruments')->insertGetId([
            'underlying_id' => $this->underlyingId, 'product_id' => null, 'exchange_segment_id' => 1,
            'kind' => $kind, 'symbol' => $symbol,
            'canonical_key' => $canonicalKey ?? 'MCX:CRUDE:FUT:'.$expiry,
            'expiry_date' => $expiry, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function bar(int $instrumentId, string $ts, float $close, ?float $oi = null): void
    {
        DB::table('instrument_bars')->insert([
            'instrument_id' => $instrumentId, 'granularity' => 'm1', 'ts_utc' => $ts,
            'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => 10, 'open_interest' => $oi, 'provider' => 'smartapi', 'grade' => 0,
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
