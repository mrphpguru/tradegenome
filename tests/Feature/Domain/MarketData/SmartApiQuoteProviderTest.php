<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiQuoteProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmartApiQuoteProviderTest extends TestCase
{
    use RefreshDatabase;

    private function configureSmartApi(): void
    {
        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test',
            'api_key' => 'KEY',
            'client_code' => 'C123',
            'mpin' => '1234',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);
    }

    private function provider(): SmartApiQuoteProvider
    {
        $config = SmartApiConfig::fromConfig();

        return new SmartApiQuoteProvider(new SmartApiClient($config), $config, new TotpGenerator);
    }

    public function test_maps_full_mode_quote_with_oi_and_volume(): void
    {
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response([
                'status' => true, 'data' => [
                    'fetched' => [[
                        'exchange' => 'NFO', 'tradingSymbol' => 'NIFTY24000CE', 'symbolToken' => '55501',
                        'ltp' => 12.5, 'opnInterest' => 9000, 'tradeVolume' => 1234,
                        'open' => 10, 'high' => 14, 'low' => 9, 'close' => 11, 'netChange' => 1.5, 'percentChange' => 13.6,
                    ]],
                    'unfetched' => [],
                ],
            ], 200),
        ]);

        $leg = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '55501',
            'symbol' => 'NIFTY24000CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX',
            'option_type' => 'CE', 'strike_price' => 24000, 'expiry_date' => now()->addDays(3)->toDateString(),
        ]);

        $quotes = $this->provider()->quotesFor([$leg]);

        $this->assertArrayHasKey($leg->id, $quotes);
        $q = $quotes[$leg->id];
        $this->assertSame(12.5, $q->ltp);
        $this->assertSame(9000.0, $q->oi);          // opnInterest → oi
        $this->assertSame(1234.0, $q->volume);      // tradeVolume → volume
        $this->assertSame('NFO', $q->exchange);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/market/v1/quote/')
            && ($r['exchangeTokens']['NFO'][0] ?? null) === '55501'
            && ($r['mode'] ?? null) === 'FULL');
    }

    public function test_ignores_non_smartapi_instruments(): void
    {
        $this->configureSmartApi();
        Http::fake();

        $kotakLeg = InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'nse_fo', 'instrument_token' => 'X1',
            'symbol' => 'NIFTY24000CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX',
            'option_type' => 'CE', 'strike_price' => 24000, 'expiry_date' => now()->addDays(3)->toDateString(),
        ]);

        $this->assertSame([], $this->provider()->quotesFor([$kotakLeg]));
        Http::assertNothingSent();
    }
}
