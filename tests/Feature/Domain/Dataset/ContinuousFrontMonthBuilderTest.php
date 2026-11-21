<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Services\ContinuousFrontMonthBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContinuousFrontMonthBuilderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * These writers fill the retired `market_candles` store, which LegacyCandleWriteGuard blocks in production. Their
     * behaviour is tested through the guard's deliberate escape hatch; the writers themselves are due for removal
     * (docs/TODO.md G12).
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]);
    }

    private function bar(string $expiry, string $ts, float $close): void
    {
        MarketCandle::create([
            'instrument' => 'CRUDEOIL', 'segment' => 'mcx_fo', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'contract_expiry' => $expiry, 'ts' => $ts,
            'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => 1, 'oi' => null,
        ]);
    }

    public function test_stitches_the_nearest_expiry_contract_and_rolls_when_its_data_ends(): void
    {
        // JUL is front while it has data (to 06-12); AUG overlaps but is further out;
        // after JUL's data ends, AUG becomes the front (the roll), at real prices.
        $this->bar('2026-07-20', '2026-06-10 00:00:00', 100);
        $this->bar('2026-07-20', '2026-06-11 00:00:00', 101);
        $this->bar('2026-07-20', '2026-06-12 00:00:00', 102);
        $this->bar('2026-08-19', '2026-06-11 00:00:00', 200); // overlap — NOT chosen (further expiry)
        $this->bar('2026-08-19', '2026-06-12 00:00:00', 201);
        $this->bar('2026-08-19', '2026-06-13 00:00:00', 202); // JUL has no data here → AUG is front

        $written = app(ContinuousFrontMonthBuilder::class)
            ->build('CRUDEOIL', Granularity::D1, DataSource::SmartApiHistorical);

        $this->assertSame(4, $written); // 06-10..06-13

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-01'),
            CarbonImmutable::parse('2026-06-30'),
            Granularity::D1,
        );
        $series = app(DatasetGateway::class)->read(new DatasetQuery(
            DatasetKind::Candle, 'CRUDEOIL', $window, DataSource::SmartApiHistorical, contractExpiry: 'front',
        ));

        $closes = array_map(fn ($b) => $b->close, $series->points);
        // JUL prices while front, then a real-price roll up to AUG on 06-13.
        $this->assertSame([100.0, 101.0, 102.0, 202.0], $closes);
    }

    public function test_is_idempotent(): void
    {
        $this->bar('2026-07-20', '2026-06-10 00:00:00', 100);
        $builder = app(ContinuousFrontMonthBuilder::class);

        $builder->build('CRUDEOIL', Granularity::D1, DataSource::SmartApiHistorical);
        $builder->build('CRUDEOIL', Granularity::D1, DataSource::SmartApiHistorical);

        $this->assertSame(1, MarketCandle::where('contract_expiry', 'front')->count());
    }
}
