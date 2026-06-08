<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoExecutionFetcher;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoPositionNormalizer;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSessionProvider;
use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\BrokerImport\Enums\BrokerSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KotakNeoFeedTest extends TestCase
{
    private function client(): KotakNeoSidecarClient
    {
        return new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5);
    }

    public function test_fetcher_pulls_and_normalizes_positions_with_the_shared_secret(): void
    {
        Http::fake([
            'http://sidecar.test/positions' => Http::response(['positions' => [[
                'symbol' => 'BANKNIFTY 48000 CALL 29 MAY NSE', 'underlying' => 'BANKNIFTY',
                'strike' => 48000, 'opt_type' => 'CALL', 'expiry' => '2026-05-29',
                'exchange' => 'NSE', 'product' => 'NRML',
                'buy_qty' => 30, 'buy_avg' => '120.00', 'sell_qty' => 30, 'sell_avg' => '150.00',
                'realized_pnl' => '900.00', 'net_qty' => 0,
            ]]], 200),
        ]);

        $fetcher = new KotakNeoExecutionFetcher($this->client(), new KotakNeoPositionNormalizer());
        $rows = $fetcher->fetchClosedPositions(1, CarbonImmutable::parse('2026-05-29', 'Asia/Kolkata'));

        $this->assertCount(1, $rows);
        $this->assertSame('BANKNIFTY 48000 CALL 29 MAY NSE', $rows[0]->symbolRaw);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Sidecar-Key', 'shhh'));
    }

    public function test_fetcher_declares_kotak_neo_positions_as_its_source(): void
    {
        $fetcher = new KotakNeoExecutionFetcher($this->client(), new KotakNeoPositionNormalizer());

        $this->assertSame(BrokerSource::KotakNeoPositions, $fetcher->source());
    }

    public function test_session_provider_reports_connected_from_the_sidecar(): void
    {
        Http::fake([
            'http://sidecar.test/session/status' => Http::response(['connected' => true, 'since' => '2026-05-29T03:45:00Z'], 200),
        ]);

        $provider = new KotakNeoSessionProvider($this->client());

        $this->assertTrue($provider->isConnected(1));
    }

    public function test_session_provider_is_false_when_the_sidecar_is_unreachable(): void
    {
        Http::fake([
            'http://sidecar.test/session/status' => Http::response('', 500),
        ]);

        $provider = new KotakNeoSessionProvider($this->client());

        $this->assertFalse($provider->isConnected(1));
    }
}
