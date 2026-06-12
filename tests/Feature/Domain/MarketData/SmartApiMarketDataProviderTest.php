<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmartApiMarketDataProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brokerfeed.smartapi', [
            'base'        => 'https://smartapi.test',
            'api_key'     => 'TESTKEY',
            'client_code' => 'TESTCODE',
            'mpin'        => '1234',
            'totp_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]);
        config()->set('marketdata.candle.provider', 'smartapi');

        $this->user = User::factory()->create();
        config()->set('marketdata.candle.smartapi_user_id', $this->user->id);

        // Fresh SmartAPI session so the provider reuses it instead of logging in.
        app(BrokerSessionRepository::class)->store(new BrokerSessionData(
            userId: $this->user->id,
            provider: BrokerProvider::SmartApi,
            clientCode: 'TESTCODE',
            jwtToken: 'JWT',
            refreshToken: 'REF',
            feedToken: 'FEED',
            status: BrokerSessionStatus::Active,
            issuedAt: CarbonImmutable::now(),
            expiresAt: null,
        ));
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

    public function test_resolves_smartapi_token_and_maps_candles(): void
    {
        $this->seedReliance();

        Http::fake([
            '*getCandleData*' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => [
                    ['2026-06-10T09:15:00+05:30', 2500, 2520.5, 2495, 2510, 1000],
                    ['2026-06-10T09:20:00+05:30', 2510, 2530, 2505.25, 2525, 1200],
                ],
            ], 200),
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

        // Right token + interval mapping, and the fresh session was reused (no login).
        Http::assertSent(fn ($r) => str_contains($r->url(), 'getCandleData')
            && $r['symboltoken'] === '2885'
            && $r['interval'] === 'FIVE_MINUTE'
            && $r['exchange'] === 'NSE');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'loginByPassword'));
    }

    public function test_returns_empty_when_instrument_cannot_be_resolved(): void
    {
        Http::fake(); // nothing should be called

        $candles = app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('UNLISTED-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        $this->assertSame([], $candles);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'getCandleData'));
    }

    public function test_does_not_pick_up_a_kotak_token_for_the_same_symbol(): void
    {
        // A Kotak row for the same symbol must be ignored — provider is source-pinned.
        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'NSE', 'instrument_token' => 'KOTAK999',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ', 'is_active' => true,
        ]);
        $this->seedReliance();

        Http::fake(['*getCandleData*' => Http::response([
            'status' => true, 'message' => 'SUCCESS', 'errorcode' => '', 'data' => [],
        ], 200)]);

        app(MarketDataProvider::class)->getCandles(
            new MarketInstrument('RELIANCE-EQ', Market::NSE),
            CarbonImmutable::parse('2026-06-10 09:15'),
            CarbonImmutable::parse('2026-06-10 09:25'),
            Timeframe::M5,
        );

        Http::assertSent(fn ($r) => str_contains($r->url(), 'getCandleData') && $r['symboltoken'] === '2885');
    }

    public function test_binding_switches_on_config(): void
    {
        config()->set('marketdata.candle.provider', 'smartapi');
        $this->assertInstanceOf(SmartApiMarketDataProvider::class, app(MarketDataProvider::class));

        config()->set('marketdata.candle.provider', 'fake');
        $this->assertInstanceOf(FakeMarketDataProvider::class, app(MarketDataProvider::class));
    }
}
