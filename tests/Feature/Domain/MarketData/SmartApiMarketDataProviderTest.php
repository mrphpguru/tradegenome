<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmartApiMarketDataProviderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brokerfeed.smartapi', [
            'base'               => 'https://smartapi.test',
            'api_key'            => 'FEEDKEY',
            'historical_api_key' => 'HISTKEY',
            'client_code'        => 'TESTCODE',
            'mpin'               => '1234',
            'totp_secret'        => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]);
        config()->set('marketdata.candle.provider', 'smartapi');
    }

    private function seedReliance(): void
    {
        InstrumentMaster::create([
            'source'           => 'smartapi',
            'exchange'         => 'NSE',
            'instrument_token' => '2885',
            'symbol'           => 'RELIANCE-EQ',
            'name'             => 'RELIANCE',
            'instrument_type'  => 'EQ',
            'is_active'        => true,
        ]);
    }

    private function fakeLoginAndCandles(array $candleData): void
    {
        Http::fake([
            '*loginByPassword' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => ['jwtToken' => 'JWT', 'refreshToken' => 'REF', 'feedToken' => 'FEED'],
            ], 200),
            '*getCandleData*' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '', 'data' => $candleData,
            ], 200),
        ]);
    }

    public function test_resolves_token_logs_in_with_historical_key_and_maps_candles(): void
    {
        $this->seedReliance();
        $this->fakeLoginAndCandles([
            ['2026-06-10T09:15:00+05:30', 2500, 2520.5, 2495, 2510, 1000],
            ['2026-06-10T09:20:00+05:30', 2510, 2530, 2505.25, 2525, 1200],
        ]);

        $candles = app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('RELIANCE-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        $this->assertCount(2, $candles);
        $this->assertSame('2520.5', $candles[0]->high);
        $this->assertSame('2495', $candles[0]->low);
        $this->assertSame('2510', $candles[0]->close);
        $this->assertSame('1000', $candles[0]->volume);
        $this->assertNull($candles[0]->openInterest);
        $this->assertSame('2530', $candles[1]->high);

        // Login carried the HISTORICAL key (Angel ties entitlement to the session app).
        Http::assertSent(fn ($r) => str_contains($r->url(), 'loginByPassword')
            && $r->header('X-PrivateKey')[0] === 'HISTKEY');
        // Candle request: right token + interval, and also the historical key.
        Http::assertSent(fn ($r) => str_contains($r->url(), 'getCandleData')
            && $r['symboltoken'] === '2885'
            && $r['interval'] === 'FIVE_MINUTE'
            && $r['exchange'] === 'NSE'
            && $r->header('X-PrivateKey')[0] === 'HISTKEY');
    }

    public function test_get_candles_reuses_process_memo_within_the_same_minute(): void
    {
        $this->seedReliance();
        $this->fakeLoginAndCandles([
            ['2026-06-10T09:15:00+05:30', 2500, 2520.5, 2495, 2510, 1000],
        ]);

        $from = CarbonImmutable::parse('2026-06-10 09:15');
        $to = CarbonImmutable::parse('2026-06-10 09:25');
        $instrument = new MarketInstrument('RELIANCE-EQ', Market::NSE);

        $first = app(MarketDataProvider::class)->getCandles($instrument, $from, $to, Timeframe::M5);
        $second = app(MarketDataProvider::class)->getCandles($instrument, $from->addSeconds(12), $to->addSeconds(12), Timeframe::M5);

        $this->assertCount(1, $first);
        $this->assertSame($first, $second);
        Http::assertSentCount(2); // login + one getCandleData (not two candle fetches)
    }

    public function test_returns_empty_without_calling_the_api_when_unresolved(): void
    {
        Http::fake();

        $candles = app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('UNLISTED-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        $this->assertSame([], $candles);
        Http::assertNothingSent();
    }

    public function test_is_source_pinned_and_ignores_a_kotak_token_for_the_same_symbol(): void
    {
        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'NSE', 'instrument_token' => 'KOTAK999',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ', 'is_active' => true,
        ]);
        $this->seedReliance();
        $this->fakeLoginAndCandles([]);

        app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('RELIANCE-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        Http::assertSent(fn ($r) => str_contains($r->url(), 'getCandleData') && $r['symboltoken'] === '2885');
    }

    public function test_degrades_to_empty_on_api_error(): void
    {
        $this->seedReliance();
        Http::fake([
            '*loginByPassword' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => ['jwtToken' => 'JWT', 'refreshToken' => 'REF', 'feedToken' => 'FEED'],
            ], 200),
            '*getCandleData*' => Http::response([
                'status' => false, 'message' => 'Invalid API Key', 'errorcode' => 'AB1234', 'data' => null,
            ], 200),
        ]);

        $candles = app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('RELIANCE-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        $this->assertSame([], $candles);
    }

    public function test_binding_switches_on_config(): void
    {
        config()->set('marketdata.candle.provider', 'smartapi');
        $this->assertInstanceOf(SmartApiMarketDataProvider::class, app(MarketDataProvider::class));

        config()->set('marketdata.candle.provider', 'fake');
        $this->assertInstanceOf(FakeMarketDataProvider::class, app(MarketDataProvider::class));
    }
}
