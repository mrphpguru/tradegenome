<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Models\InstrumentMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncLiveCandlesCommandTest extends TestCase
{
    use RefreshDatabase;

    /** Exercises the RETIRED legacy market_candles pipeline; opt in explicitly so it stays covered. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]);
    }

    public function test_syncs_india_vix_alongside_the_other_watch_instruments(): void
    {
        config(['brokerfeed.smartapi.totp_secret' => 'JBSWY3DPEHPK3PXP']);

        // Front-month token resolution for the 4 MCX commodities needs a live instrument_master row.
        foreach (['CRUDEOIL', 'NATURALGAS', 'GOLD', 'SILVER'] as $name) {
            InstrumentMaster::create([
                'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => "TOK-{$name}",
                'symbol' => "{$name}FUT", 'name' => $name, 'instrument_type' => 'FUTCOM',
                'expiry_date' => now()->addDays(10)->toDateString(),
            ]);
        }

        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::response(['status' => true, 'data' => [
                ['2026-07-28T09:15:00+05:30', 100, 105, 99, 103, 1000],
            ]]),
        ]);

        $this->artisan('candles:sync-live', ['--minutes' => 5])->assertSuccessful();

        $vix = MarketCandle::where('instrument', 'INDIAVIX')->first();
        $this->assertNotNull($vix);
        $this->assertSame('nse_idx', $vix->segment);
        $this->assertSame('', $vix->contract_expiry);
        // Phase 1 (F2) fix applies here too — ts_utc gets populated correctly.
        $this->assertSame('2026-07-28 03:45:00', $vix->ts_utc->format('Y-m-d H:i:s'));

        Http::assertSent(fn ($r) => str_contains($r->url(), 'getCandleData') && ($r['symboltoken'] ?? null) === '99926017');
    }
}
