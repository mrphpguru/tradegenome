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
            $this->candle('NIFTY', '', sprintf('2026-06-22 09:%02d:00', 15 + $i), 100 + $i);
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
        // Stored under a dated label (the pre-P2 reality) — the continuous null-filter must still read them.
        $this->candle('CRUDEOIL', '2026-07-20', '2026-06-22 09:00:00', 7100);
        $this->candle('CRUDEOIL', '2026-07-20', '2026-06-22 09:01:00', 7101);

        $series = $this->repo->candles($continuous->load('underlying'), $this->window('2026-06-22 08:00', '2026-06-22 16:00'));

        $this->assertCount(2, $series->points);
        $this->assertSame(7100.0, $series->points[0]->close);
    }

    private function candle(string $instrument, string $expiry, string $ts, float $close): void
    {
        MarketCandle::create([
            'instrument' => $instrument, 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => $expiry, 'ts' => $ts,
            'open' => $close, 'high' => $close + 1, 'low' => $close - 1, 'close' => $close, 'volume' => 1,
        ]);
    }

    private function window(string $from, string $to): TimeWindow
    {
        return new TimeWindow(CarbonImmutable::parse($from), CarbonImmutable::parse($to), Granularity::M1);
    }
}
