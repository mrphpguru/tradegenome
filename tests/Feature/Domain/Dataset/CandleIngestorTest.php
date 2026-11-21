<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\CandleIngestor;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CandleIngestorTest extends TestCase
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
                ['2026-06-10T00:00:00+05:30', 100, 105, 99, 103, 1000],
                ['2026-06-11T00:00:00+05:30', 103, 108, 102, 107, 1200],
            ]]),
        ]);
    }

    private function reliance(): InstrumentMaster
    {
        return InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '2885',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ',
            'expiry_date' => null, 'is_active' => true,
        ]);
    }

    public function test_ingests_upserts_and_registers_the_candle_dataset(): void
    {
        $this->fakeSmartApi();
        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-09'),
            CarbonImmutable::parse('2026-06-12'),
            Granularity::D1,
        );

        $count = app(CandleIngestor::class)->ingest($this->reliance(), Granularity::D1, $window);

        $this->assertSame(2, $count);
        $this->assertDatabaseCount('market_candles', 2);
        $this->assertDatabaseHas('market_candles', [
            'instrument' => 'RELIANCE', 'source' => 'smartapi_historical',
            'granularity' => 'd1', 'segment' => 'nse_fo', 'contract_expiry' => '', 'close' => 107,
        ]);
        // The candle dataset is registered in the catalog with real coverage.
        $this->assertDatabaseHas('datasets', [
            'kind' => 'candle', 'instrument' => 'RELIANCE',
            'source' => 'smartapi_historical', 'granularity' => 'd1', 'point_count' => 2,
        ]);
    }

    public function test_command_reports_failure_when_the_feed_returns_no_candles(): void
    {
        config(['brokerfeed.smartapi.totp_secret' => 'JBSWY3DPEHPK3PXP']);
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::response(['status' => true, 'data' => []]), // dry feed
        ]);
        $this->reliance();

        // A zero-candle result is a failure, not a silent "success" (so forward:refresh-feed flags it).
        $this->artisan('dataset:ingest-candles', ['symbol' => 'RELIANCE-EQ', '--exchange' => 'NSE', '--granularity' => 'd1'])
            ->expectsOutputToContain('No candles returned')
            ->assertExitCode(1);
    }

    public function test_smartapi_ist_timestamps_are_stored_without_a_shift(): void
    {
        config(['brokerfeed.smartapi.totp_secret' => 'JBSWY3DPEHPK3PXP']);
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::response(['status' => true, 'data' => [
                ['2026-06-10T09:15:00+05:30', 100, 105, 99, 103, 1000], // NSE open, IST
            ]]),
        ]);
        $window = new TimeWindow(CarbonImmutable::parse('2026-06-10'), CarbonImmutable::parse('2026-06-11'), Granularity::M5);

        app(CandleIngestor::class)->ingest($this->reliance(), Granularity::M5, $window);

        // Legacy `ts` stays exactly as before (unchanged, still IST-labeled) — this is the F2 bug,
        // preserved deliberately for backward compat until reads cut over to `ts_utc`.
        $candle = \App\Domain\Dataset\Models\MarketCandle::first();
        $this->assertSame('2026-06-10 09:15:00', $candle->ts->format('Y-m-d H:i:s'));
        // Phase 1 (F2) — `ts_utc` holds the genuinely correct UTC instant (09:15 IST = 03:45 UTC).
        $this->assertSame('2026-06-10 03:45:00', $candle->ts_utc->format('Y-m-d H:i:s'));
    }

    public function test_re_ingesting_the_same_window_is_idempotent(): void
    {
        $this->fakeSmartApi();
        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-09'),
            CarbonImmutable::parse('2026-06-12'),
            Granularity::D1,
        );
        $row = $this->reliance();

        app(CandleIngestor::class)->ingest($row, Granularity::D1, $window);
        app(CandleIngestor::class)->ingest($row, Granularity::D1, $window);

        $this->assertDatabaseCount('market_candles', 2); // upsert, not duplicate
    }
}
