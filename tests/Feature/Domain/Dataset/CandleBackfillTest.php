<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CandleBackfillTest extends TestCase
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

    private function fakeSmartApi(): void
    {
        config(['brokerfeed.smartapi.totp_secret' => 'JBSWY3DPEHPK3PXP']);
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::response(['status' => true, 'data' => [
                ['2026-06-11T00:00:00+05:30', 100, 105, 99, 103, 1000],
                ['2026-06-12T00:00:00+05:30', 103, 108, 102, 107, 1200],
            ]]),
        ]);
    }

    private function contract(string $symbol, string $expiry, int $token): void
    {
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => (string) $token,
            'symbol' => $symbol, 'name' => 'CRUDEOIL', 'instrument_type' => 'FUTCOM',
            'expiry_date' => $expiry, 'is_active' => true,
        ]);
    }

    public function test_ingest_chunks_a_long_window_under_the_interval_cap(): void
    {
        $this->fakeSmartApi();
        $this->contract('CRUDEOIL20JUL26FUT', '2026-07-20', 1);
        $row = InstrumentMaster::first();

        // 90 days at m1 → cap is 30 days/request → 3 chunks → 3 getCandleData calls.
        $to = CarbonImmutable::now();
        $window = new TimeWindow($to->subDays(90), $to, Granularity::M1);
        app(CandleIngestor::class)->ingest($row, Granularity::M1, $window);

        $candleCalls = Http::recorded(fn ($request) => str_contains($request->url(), 'getCandleData'))->count();
        $this->assertSame(3, $candleCalls);
    }

    public function test_backfill_ingests_all_contracts_then_builds_continuous(): void
    {
        $this->fakeSmartApi();
        $this->contract('CRUDEOIL20JUL26FUT', '2026-07-20', 1);
        $this->contract('CRUDEOIL19AUG26FUT', '2026-08-19', 2);

        $this->artisan('dataset:backfill-futures', [
            'underlying' => 'CRUDEOIL', '--exchange' => 'MCX', '--granularity' => 'd1', '--months' => 3,
        ])->assertSuccessful();

        // Both contracts ingested.
        $this->assertDatabaseHas('market_candles', ['instrument' => 'CRUDEOIL', 'contract_expiry' => '2026-07-20']);
        $this->assertDatabaseHas('market_candles', ['instrument' => 'CRUDEOIL', 'contract_expiry' => '2026-08-19']);
        // Continuous front-month built (nearest expiry per ts → JUL); 2 timestamps.
        $this->assertSame(2, MarketCandle::where('contract_expiry', 'front')->count());
    }
}
