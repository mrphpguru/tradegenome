<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Services\CandleWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * Canonical Candle Identity (Market Data v1 §5A). Proves the invariant: it is structurally
 * impossible to hold two canonical candles for one (instrument, granularity, contract_expiry, ts).
 * `source` is provenance, not identity — a second provider updates the row in place.
 */
class CandleCanonicalIdentityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * These tests exercise the RETIRED legacy market_candles pipeline, which LegacyCandleWriteGuard
     * blocks by default. Opting in explicitly keeps the coverage honest: the code still exists, so
     * it stays tested, but nothing here can pass by accident once the path is deleted.
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]);
    }
    use SeedsCanonicalInstrument;

    public function test_two_sources_at_the_same_identity_collapse_to_one_canonical_candle(): void
    {
        $instrument = $this->seedCanonicalInstrument('NIFTY')->load('underlying', 'segment');
        $ts = CarbonImmutable::now()->subDay()->setTime(9, 15);
        $writer = app(CandleWriter::class);

        $writer->write($instrument, Granularity::M1, DataSource::SmartApiHistorical,
            [new Bar($ts, 100, 101, 99, 100, 500)]);
        // A different provider writes the SAME minute with different values.
        $writer->write($instrument, Granularity::M1, DataSource::KotakLive,
            [new Bar($ts, 100, 105, 98, 102, 700)]);

        $rows = MarketCandle::where('instrument', 'NIFTY')->where('granularity', 'm1')->get();

        $this->assertCount(1, $rows, 'exactly one canonical candle per identity');
        $this->assertSame('kotak_live', $rows->first()->source, 'source is provenance = last writer');
        $this->assertSame('105.0000', $rows->first()->high, 'value updated in place, not duplicated');
    }

    public function test_database_rejects_a_duplicate_canonical_identity_across_sources(): void
    {
        $ts = CarbonImmutable::now()->subDay()->setTime(9, 15)->toDateTimeString();
        $base = [
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'granularity' => 'm1',
            'contract_expiry' => '', 'ts' => $ts,
            'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ];

        DB::table('market_candles')->insert($base + ['source' => 'smartapi_historical']);

        // Same identity, DIFFERENT source — under the old (source-in-identity) schema this was a
        // second legal row; now it must violate the canonical unique key.
        $this->expectException(QueryException::class);
        DB::table('market_candles')->insert($base + ['source' => 'kotak_live']);
    }
}
