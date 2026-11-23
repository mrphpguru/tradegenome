<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Provider\Limits\ProviderUsage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** doc 17 Z2: every request to a market-data source is counted per provider per minute / day; never breaks a request. */
class ProviderUsageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['brokerfeed.smartapi.base' => 'https://smartapi.test', 'brokerfeed.kotakneo.sidecar_url' => 'http://127.0.0.1:8765',
            'fyers.sidecar_url' => 'http://127.0.0.1:8767']);
    }

    public function test_requests_are_told_apart_by_the_configured_address(): void
    {
        $u = new ProviderUsage;
        $this->assertSame(['smartapi', 'quote'], $u->classify('https://smartapi.test/rest/secure/angelbroking/market/v1/quote/'));
        $this->assertSame(['kotak', 'quotes'], $u->classify('http://127.0.0.1:8765/quotes?x=1'));
        $this->assertSame(['fyers', 'history'], $u->classify('http://127.0.0.1:8767/history'));
        $this->assertNull($u->classify('https://api.telegram.org/bot/sendMessage'));
    }

    public function test_every_outgoing_request_to_a_source_is_counted_by_minute_day_and_endpoint(): void
    {
        $calls = [];
        $pipe = new class($calls)
        {
            public function __construct(public array &$calls) {}

            public function __call($name, $args)
            {
                $this->calls[] = [$name, $args[0], $args[1] ?? null];

                return $this;
            }
        };
        Redis::shouldReceive('pipeline')->once()->andReturnUsing(fn ($cb) => $cb($pipe));
        Http::fake(['*' => Http::response(['ok' => true])]);

        Http::get('http://127.0.0.1:8767/history');
        Http::get('https://example.com/not-a-source');  // not counted

        $keys = array_map(fn ($c) => $c[0].' '.$c[1], $calls);
        $this->assertContains('incr md:usage:fyers:m:'.gmdate('YmdHi'), $keys);
        $this->assertContains('incr md:usage:fyers:d:'.gmdate('Ymd'), $keys);
        $this->assertNotEmpty(array_filter($keys, fn ($k) => str_starts_with($k, 'incr md:usage:fyers:s:')), 'the per-second count');
        $this->assertContains(['hincrby', 'md:usage:fyers:ep:'.gmdate('Ymd'), 'history'], $calls);
    }

    public function test_a_status_check_the_sidecar_answers_itself_is_listed_but_not_counted_against_the_budget(): void
    {
        $calls = [];
        $pipe = new class($calls)
        {
            public function __construct(public array &$calls) {}

            public function __call($name, $args)
            {
                $this->calls[] = [$name, $args[0], $args[1] ?? null];

                return $this;
            }
        };
        Redis::shouldReceive('pipeline')->once()->andReturnUsing(fn ($cb) => $cb($pipe));

        (new ProviderUsage)->record('http://127.0.0.1:8767/status');

        $this->assertContains(['hincrby', 'md:usage:fyers:ep:'.gmdate('Ymd'), 'status'], $calls);
        $this->assertEmpty(array_filter($calls, fn ($c) => $c[0] === 'incr'), 'no minute, day or second count');
    }

    public function test_a_redis_failure_never_breaks_the_request(): void
    {
        Redis::shouldReceive('pipeline')->andThrow(new \RuntimeException('redis down'));
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->assertTrue(Http::get('http://127.0.0.1:8765/quotes')->json('ok'));
    }
}
