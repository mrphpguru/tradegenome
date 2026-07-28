<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;
use App\Domain\MarketData\Providers\SmartApiQuoteProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmartApiChainCaptureProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_captures_a_chain_from_smartapi_instruments_and_quotes(): void
    {
        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'api_key' => 'KEY', 'client_code' => 'C123',
            'mpin' => '1234', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);

        $expiry = now()->addDays(4)->toDateString();

        // Future (for the ATM reference) + 90/100/110 CE/PE legs, all source='smartapi' on NFO.
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '900',
            'symbol' => 'TESTCFUT', 'name' => 'TESTC', 'instrument_type' => 'FUTIDX', 'expiry_date' => $expiry,
        ]);
        $token = 1000;
        foreach ([90, 100, 110] as $strike) {
            foreach (['CE', 'PE'] as $type) {
                InstrumentMaster::create([
                    'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => (string) (++$token),
                    'symbol' => "TESTC{$strike}{$type}", 'name' => 'TESTC', 'instrument_type' => 'OPTIDX',
                    'option_type' => $type, 'strike_price' => $strike, 'expiry_date' => $expiry,
                ]);
            }
        }

        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => function ($request) {
                $tokens = $request['exchangeTokens']['NFO'] ?? [];
                $fetched = [];
                foreach ($tokens as $t) {
                    $fetched[] = match ($t) {
                        '900' => ['exchange' => 'NFO', 'symbolToken' => '900', 'ltp' => 100, 'opnInterest' => 500, 'tradeVolume' => 0],
                        default => ['exchange' => 'NFO', 'symbolToken' => $t, 'ltp' => 5, 'opnInterest' => 30, 'tradeVolume' => 7],
                    };
                }

                return Http::response(['status' => true, 'data' => ['fetched' => $fetched, 'unfetched' => []]], 200);
            },
        ]);

        $config = SmartApiConfig::fromConfig();
        $provider = new SmartApiChainCaptureProvider(
            new SmartApiQuoteProvider(new SmartApiClient($config), $config, new TotpGenerator),
            app(SpotReferenceResolver::class),
        );

        $chain = $provider->captureChain(['name' => 'TESTC', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertNotNull($chain);
        $this->assertSame('ok', $chain->status);
        $this->assertSame('nse_fo', $chain->segment);       // canonical segment persisted, not 'NFO'
        $this->assertSame(6, $chain->quotedLegs);
        $this->assertCount(3, $chain->rows);
        $this->assertSame(100.0, $chain->futureRef);
        $this->assertSame(100.0, $chain->atm);
    }

    public function test_returns_null_when_no_smartapi_instruments_exist(): void
    {
        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);
        Http::fake();

        $config = SmartApiConfig::fromConfig();
        $provider = new SmartApiChainCaptureProvider(
            new SmartApiQuoteProvider(new SmartApiClient($config), $config, new TotpGenerator),
            app(SpotReferenceResolver::class),
        );

        $chain = $provider->captureChain(['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertNull($chain);   // no source='smartapi' rows → provider yields nothing → failover
    }
}
