<?php

namespace Tests\Feature\Domain\MarketData\Consumption;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Consumption\MarketDataRepository;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P1 acceptance: reading market data through the new canonical-instrument facade returns
 * exactly the rows the legacy store holds — proving the abstraction preserves behaviour.
 */
class MarketDataRepositoryParityTest extends TestCase
{
    use RefreshDatabase;

    private MarketDataRepository $repo;
    private ExchangeSegment $segment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = app(MarketDataRepository::class);
        $exchange = Exchange::create(['code' => 'NSE', 'name' => 'NSE']);
        $this->segment = ExchangeSegment::create([
            'exchange_id' => $exchange->id, 'code' => 'NSE_IDX', 'name' => 'NSE Index', 'kind' => 'index',
            'session_open' => '09:15:00', 'session_close' => '15:30:00',
        ]);
    }

    public function test_reads_index_spot_candles_by_canonical_instrument(): void
    {
        $instrument = Instrument::create([
            'exchange_segment_id' => $this->segment->id, 'kind' => Instrument::KIND_INDEX,
            'symbol' => 'NIFTY', 'canonical_key' => 'NSE_IDX|NIFTY|spot',
        ]);
        foreach (range(0, 2) as $i) {
            $this->bar($instrument, sprintf('2026-06-22 09:%02d:00', 15 + $i), 100 + $i);
        }

        $series = $this->repo->candles($instrument, $this->window('2026-06-22 09:00', '2026-06-22 16:00'));

        $this->assertCount(3, $series->points);
        $this->assertSame(100.0, $series->points[0]->close);
        $this->assertSame(102.0, $series->points[2]->close);
    }

    public function test_continuous_future_reads_rows_regardless_of_contract_label(): void
    {
        $underlying = Underlying::create(['exchange_segment_id' => $this->segment->id, 'symbol' => 'CRUDEOIL', 'asset_class' => 'commodity']);
        $continuous = Instrument::create([
            'underlying_id' => $underlying->id, 'exchange_segment_id' => $this->segment->id,
            'kind' => Instrument::KIND_CONTINUOUS_FUTURE, 'symbol' => 'CRUDEOIL!1',
            'canonical_key' => 'MCX_FUT|CRUDEOIL|continuous',
        ]);
        // A continuous contract is not a real instrument and holds no bars of its own — it is
        // STITCHED from the dated contracts that were front-month at each minute. So the bars live
        // on the dated contract, and reading the continuous series must find them there.
        $dated = Instrument::create([
            'underlying_id' => $underlying->id, 'exchange_segment_id' => $this->segment->id,
            'kind' => Instrument::KIND_FUTURE, 'symbol' => 'CRUDEOIL20JUL26FUT',
            'canonical_key' => 'MCX:CRUDEOIL:FUT:20260720', 'expiry_date' => '2026-07-20',
        ]);
        $this->bar($dated, '2026-06-22 09:00:00', 7100);
        $this->bar($dated, '2026-06-22 09:01:00', 7101);

        $series = $this->repo->candles($continuous->load('underlying'), $this->window('2026-06-22 08:00', '2026-06-22 16:00'));

        $this->assertCount(2, $series->points);
        $this->assertSame(7100.0, $series->points[0]->close);
    }

    /**
     * Seeds the CANONICAL store, because that is now what the facade reads.
     *
     * These tests were written against `market_candles` to prove the canonical-instrument facade
     * returned the same rows the legacy store held. That parity was the point when legacy was the
     * store of record; since Phase 3 Slice 1 it is `instrument_bars`, so the same assertions now
     * belong against the same instrument in the new store.
     */
    private function bar(Instrument $instrument, string $ts, float $close): void
    {
        \Illuminate\Support\Facades\DB::table('instrument_bars')->insert([
            'instrument_id' => $instrument->id, 'granularity' => 'm1', 'ts_utc' => $ts,
            'open' => $close, 'high' => $close + 1, 'low' => $close - 1, 'close' => $close,
            'volume' => 1, 'open_interest' => null, 'provider' => 'smartapi', 'grade' => 0,
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function window(string $from, string $to): TimeWindow
    {
        return new TimeWindow(CarbonImmutable::parse($from), CarbonImmutable::parse($to), Granularity::M1);
    }
}
