<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiConfig;
use App\Domain\BrokerFeed\Services\TotpGenerator;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiQuoteProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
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

    public function test_a_dropped_connection_is_retried_once_not_a_lost_chain(): void
    {
        // 7 Dec 2026: Angel's endpoint dropped new connections for hours; one quote call failing to connect made the
        // whole MCX chain fail over or go partial. A quote is a read, so it is asked again once.
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Connection timeout after 5000 ms')
                ->push(['status' => true, 'data' => ['fetched' => [[
                    'exchange' => 'MCX', 'tradingSymbol' => 'NATURALGAS26DEC300CE', 'symbolToken' => '77701',
                    'ltp' => 9.5, 'opnInterest' => 100, 'tradeVolume' => 5,
                ]], 'unfetched' => []]], 200),
        ]);

        $leg = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => '77701',
            'symbol' => 'NATURALGAS26DEC300CE', 'name' => 'NATURALGAS', 'instrument_type' => 'OPTFUT',
            'option_type' => 'CE', 'strike_price' => 300, 'expiry_date' => now()->addDays(10)->toDateString(),
        ]);

        $quotes = $this->provider()->quotesFor([$leg]);

        $this->assertSame(9.5, $quotes[$leg->id]->ltp);
        Http::assertSentCount(3);   // login + the dropped quote + its retry
    }

    public function test_an_http_error_is_not_retried(): void
    {
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response(['status' => false], 500),
        ]);
        $leg = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => '77702',
            'symbol' => 'NATURALGAS26DEC300PE', 'name' => 'NATURALGAS', 'instrument_type' => 'OPTFUT',
            'option_type' => 'PE', 'strike_price' => 300, 'expiry_date' => now()->addDays(10)->toDateString(),
        ]);

        try {
            $this->provider()->quotesFor([$leg]);
            $this->fail('an HTTP 500 must still fail the quote');
        } catch (\App\Domain\BrokerFeed\Exceptions\BrokerFeedException $e) {
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
        Http::assertSentCount(2);   // login + one quote, no retry
    }

    public function test_maps_circuit_limits_and_depth_when_present(): void
    {
        // Verified live 2026-07-27 against a real MCX FULL-mode quote — these are the actual
        // field names/shapes SmartAPI returns (docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md,
        // Phase 0 MF-17/MF-32), not a guess.
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response([
                'status' => true, 'data' => [
                    'fetched' => [[
                        'exchange' => 'MCX', 'tradingSymbol' => 'GOLD05AUG26FUT', 'symbolToken' => '466583',
                        'ltp' => 143075, 'opnInterest' => 4443, 'tradeVolume' => 3779,
                        'lowerCircuit' => 138813, 'upperCircuit' => 147399,
                        'depth' => [
                            'buy' => [['price' => 143060, 'quantity' => 3, 'orders' => 1]],
                            'sell' => [['price' => 143088, 'quantity' => 1, 'orders' => 1]],
                        ],
                    ]],
                    'unfetched' => [],
                ],
            ], 200),
        ]);

        $future = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => '466583',
            'symbol' => 'GOLD05AUG26FUT', 'name' => 'GOLD', 'instrument_type' => 'FUTCOM',
            'expiry_date' => now()->addDays(10)->toDateString(),
        ]);

        $q = $this->provider()->quotesFor([$future])[$future->id];

        $this->assertSame(138813.0, $q->lowerCircuit);
        $this->assertSame(147399.0, $q->upperCircuit);
        $this->assertSame(143060.0, $q->depth['buy'][0]['price']);
        $this->assertSame(143088.0, $q->depth['sell'][0]['price']);
    }

    public function test_depth_and_circuit_are_null_when_absent(): void
    {
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response([
                'status' => true, 'data' => [
                    'fetched' => [['exchange' => 'NFO', 'tradingSymbol' => 'NIFTY24000CE', 'symbolToken' => '55501', 'ltp' => 12.5]],
                    'unfetched' => [],
                ],
            ], 200),
        ]);

        $leg = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '55501',
            'symbol' => 'NIFTY24000CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX',
            'option_type' => 'CE', 'strike_price' => 24000, 'expiry_date' => now()->addDays(3)->toDateString(),
        ]);

        $q = $this->provider()->quotesFor([$leg])[$leg->id];

        $this->assertNull($q->lowerCircuit);
        $this->assertNull($q->upperCircuit);
        $this->assertNull($q->depth);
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

    /** doc 17: every capture run is its own process; a login per run per minute got 403s (23 Nov) — one shared login. */
    public function test_separate_processes_share_one_login_and_an_expired_token_logs_in_once_more(): void
    {
        $this->configureSmartApi();
        $quote = ['status' => true, 'data' => ['fetched' => [['exchange' => 'NFO', 'symbolToken' => '55501', 'ltp' => 1]], 'unfetched' => []]];
        $expired = 0;
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt-1', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => function () use ($quote, &$expired) {
                return $expired-- > 0 ? Http::response(['status' => false, 'message' => 'Invalid Token', 'errorcode' => 'AG8001'], 401)
                    : Http::response($quote, 200);
            },
        ]);
        $leg = InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '55501', 'symbol' => 'NIFTY24000CE',
            'name' => 'NIFTY', 'instrument_type' => 'OPTIDX', 'option_type' => 'CE', 'strike_price' => 24000,
            'expiry_date' => now()->addDays(3)->toDateString(),
        ]);
        $logins = fn () => count(Http::recorded(fn ($r) => str_contains($r->url(), 'loginByPassword')));

        $this->provider()->quotesFor([$leg]);
        $this->provider()->quotesFor([$leg]);  // a second process: no login of its own
        $this->assertSame(1, $logins());

        $expired = 1;  // the shared token expired
        $this->provider()->quotesFor([$leg]);
        $this->assertSame(2, $logins());
    }

    /** doc 17: every SmartAPI call takes a slot in the limiter all processes share (per group: quotes, candles, login). */
    public function test_each_call_waits_for_a_slot_in_the_shared_limiter_of_its_group(): void
    {
        $this->configureSmartApi();
        config(['brokerfeed.smartapi.shared_limiter' => true]);
        $groups = [];
        $builder = new class($groups)
        {
            public function __construct(public array &$groups) {}

            public function allow($n)
            {
                return $this;
            }

            public function every($s)
            {
                return $this;
            }

            public function block($s)
            {
                return $this;
            }

            public function then($cb)
            {
                return $cb();
            }
        };
        Redis::shouldReceive('throttle')->andReturnUsing(function ($key) use ($builder) {
            $builder->groups[] = $key;

            return $builder;
        });
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response(['status' => true,
                'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f']], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => Http::response(['status' => true,
                'data' => ['fetched' => [], 'unfetched' => []]], 200),
        ]);
        $leg = InstrumentMaster::create(['source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '55501',
            'symbol' => 'NIFTY24000CE', 'name' => 'NIFTY', 'instrument_type' => 'OPTIDX', 'option_type' => 'CE',
            'strike_price' => 24000, 'expiry_date' => now()->addDays(3)->toDateString()]);

        $this->provider()->quotesFor([$leg]);

        $this->assertSame(['smartapi:limit:login', 'smartapi:limit:quotes'], $groups);
    }

    public function test_a_request_is_split_into_batches_of_at_most_fifty_tokens(): void
    {
        $tokens = ['NFO' => array_map('strval', range(1, 24)), 'BFO' => array_map('strval', range(101, 108)), 'MCX' => array_map('strval', range(201, 223))];
        $b = SmartApiQuoteProvider::batches($tokens);

        $this->assertCount(2, $b);
        $this->assertSame(50, array_sum(array_map('count', $b[0])));
        $this->assertSame(5, array_sum(array_map('count', $b[1])));
        $this->assertSame(['NFO', 'BFO', 'MCX'], array_keys($b[0]));
        $this->assertSame(['MCX' => ['219', '220', '221', '222', '223']], $b[1]);
        $this->assertSame([], SmartApiQuoteProvider::batches([]));
    }

    public function test_fifty_five_tokens_go_as_two_requests_and_every_answer_is_kept(): void
    {
        $this->configureSmartApi();
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response([
                'status' => true, 'data' => ['jwtToken' => 'jwt', 'refreshToken' => 'r', 'feedToken' => 'f'],
            ], 200),
            'https://smartapi.test/rest/secure/angelbroking/market/v1/quote/' => function ($request) {
                $this->assertLessThanOrEqual(50, array_sum(array_map('count', $request['exchangeTokens'])), 'never more than 50 per request');
                $rows = [];
                foreach ($request['exchangeTokens'] as $ex => $tokens) {
                    foreach ($tokens as $t) {
                        $rows[] = ['exchange' => $ex, 'symbolToken' => $t, 'tradingSymbol' => 'S'.$t, 'ltp' => 1, 'opnInterest' => 5];
                    }
                }

                return Http::response(['status' => true, 'data' => ['fetched' => $rows, 'unfetched' => []]], 200);
            },
        ]);

        $quotes = $this->provider()->quotesForTokens(['MCX' => array_map('strval', range(1, 55))]);

        $this->assertCount(55, $quotes);
        Http::assertSentCount(3);  // one login + two quote requests
    }
}
