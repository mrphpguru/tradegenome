<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Long-backfill resilience for SmartAPI candles: re-login when the session jwt expires
 * mid-run, and back off + retry on rate-limiting. Both retries live in candlesForRow.
 */
class SmartApiCandleRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Before anything resolves SmartApiConfig (a singleton read from config): `app(Provider)->candlesForRow($this->reliance())`
        // builds the provider before its argument runs, so a secret set inside reliance() came too late.
        config(['brokerfeed.smartapi.totp_secret' => 'JBSWY3DPEHPK3PXP']);
    }

    private function reliance(): InstrumentMaster
    {
        return InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '2885',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ',
            'expiry_date' => null, 'is_active' => true,
        ]);
    }

    private function fetch(): array
    {
        return app(SmartApiMarketDataProvider::class)->candlesForRow(
            $this->reliance(),
            CarbonImmutable::parse('2026-06-10'),
            CarbonImmutable::parse('2026-06-12'),
            Timeframe::D1,
        );
    }

    public function test_re_logs_in_when_the_session_token_expires_mid_run(): void
    {
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::sequence()
                ->push(['status' => false, 'message' => 'Invalid Token', 'errorcode' => 'AB1010'], 200)
                ->push(['status' => true, 'data' => [['2026-06-11T00:00:00+05:30', 100, 105, 99, 103, 1000]]], 200),
        ]);

        $candles = $this->fetch();

        $this->assertCount(1, $candles); // recovered after re-login
        $logins = Http::recorded(fn ($request) => str_contains($request->url(), 'loginByPassword'))->count();
        $this->assertSame(2, $logins); // initial + one re-login
    }

    public function test_backs_off_and_retries_when_rate_limited(): void
    {
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::sequence()
                ->push('', 429) // rate limited → transport error
                ->push(['status' => true, 'data' => [['2026-06-11T00:00:00+05:30', 100, 105, 99, 103, 1000]]], 200),
        ]);

        $candles = $this->fetch();

        $this->assertCount(1, $candles); // recovered after backoff
    }

    public function test_separate_bar_sync_runs_share_one_login(): void
    {
        // 24 Nov 2026: one login per 2-minute bar-sync run (435 a day) — SmartAPI refused every bar request
        Http::fake([
            '*loginByPassword' => Http::response(['status' => true, 'data' => ['jwtToken' => 'jwt']]),
            '*getCandleData' => Http::response(['status' => true, 'data' => [['2026-06-11T00:00:00+05:30', 100, 105, 99, 103, 1000]]], 200),
        ]);
        $row = $this->reliance();
        $get = fn () => app(SmartApiMarketDataProvider::class)->candlesForRow($row, CarbonImmutable::parse('2026-06-10'),
            CarbonImmutable::parse('2026-06-12'), Timeframe::D1);
        $get();
        $this->app->forgetInstance(SmartApiMarketDataProvider::class);   // a new run is a new process
        $get();

        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r->url(), 'loginByPassword'))->count());
    }
}
