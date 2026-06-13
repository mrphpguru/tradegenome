<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Readers\CandleReader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CandleReaderTest extends TestCase
{
    use RefreshDatabase;

    private function candle(string $ts, string $granularity, float $close, ?int $volume = 1000): void
    {
        MarketCandle::create([
            'instrument' => 'TIDX', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => $granularity, 'contract_expiry' => '', 'ts' => $ts,
            'open' => $close - 1, 'high' => $close + 2, 'low' => $close - 3, 'close' => $close,
            'volume' => $volume, 'oi' => null,
        ]);
    }

    private function window(Granularity $g): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-06-10 00:00:00'),
            CarbonImmutable::parse('2026-06-12 23:59:59'),
            $g,
        );
    }

    public function test_maps_stored_candles_into_bars(): void
    {
        $this->candle('2026-06-11 00:00:00', 'd1', 103.5, 50000);

        $series = app(CandleReader::class)->read(
            new DatasetQuery(DatasetKind::Candle, 'TIDX', $this->window(Granularity::D1), DataSource::SmartApiHistorical),
        );

        $this->assertCount(1, $series->points);
        /** @var Bar $bar */
        $bar = $series->points[0];
        $this->assertInstanceOf(Bar::class, $bar);
        $this->assertSame(103.5, $bar->close);
        $this->assertSame(105.5, $bar->high);
        $this->assertSame(50000.0, $bar->volume);
        $this->assertNull($bar->oi);
    }

    public function test_filters_by_granularity_and_window(): void
    {
        $this->candle('2026-06-11 00:00:00', 'd1', 100);
        $this->candle('2026-06-11 09:15:00', 'm5', 100);   // different granularity
        $this->candle('2026-06-20 00:00:00', 'd1', 100);   // out of window

        $series = app(CandleReader::class)->read(
            new DatasetQuery(DatasetKind::Candle, 'TIDX', $this->window(Granularity::D1), DataSource::SmartApiHistorical),
        );

        $this->assertCount(1, $series->points); // only the in-window d1 bar
    }

    public function test_pins_a_single_futures_contract_when_contract_expiry_is_given(): void
    {
        // Two contracts of the same underlying overlap in time — reads must not interleave.
        MarketCandle::create([
            'instrument' => 'CRUDEOIL', 'segment' => 'mcx_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => '2026-07-20', 'ts' => '2026-06-11 00:00:00',
            'open' => 80, 'high' => 82, 'low' => 79, 'close' => 81, 'volume' => 100, 'oi' => null,
        ]);
        MarketCandle::create([
            'instrument' => 'CRUDEOIL', 'segment' => 'mcx_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => '2026-08-19', 'ts' => '2026-06-11 00:00:00',
            'open' => 78, 'high' => 80, 'low' => 77, 'close' => 79, 'volume' => 90, 'oi' => null,
        ]);

        $query = new DatasetQuery(
            DatasetKind::Candle, 'CRUDEOIL', $this->window(Granularity::D1),
            DataSource::SmartApiHistorical, contractExpiry: '2026-07-20',
        );

        $series = app(CandleReader::class)->read($query);

        $this->assertCount(1, $series->points);
        $this->assertSame(81.0, $series->points[0]->close); // only the pinned JUL contract
    }
}
