<?php

namespace Tests\Feature\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\DTOs\BrokerSessionData;
use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmartApiExecutionFetcherTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brokerfeed.default', 'smartapi');
        config()->set('brokerfeed.smartapi', [
            'base'        => 'https://smartapi.test',
            'api_key'     => 'TESTKEY',
            'client_code' => 'TESTCODE',
            'mpin'        => '1234',
            'totp_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]);

        $this->user = User::factory()->create();

        // A fresh session so the fetcher reuses it instead of logging in.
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

    public function test_fetches_and_normalizes_closed_positions(): void
    {
        Http::fake([
            '*getPosition' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => [
                    [
                        'tradingsymbol' => 'NIFTY26JUN2419500CE', 'symbolname' => 'NIFTY',
                        'optiontype' => 'CE', 'exchange' => 'NFO', 'producttype' => 'CARRYFORWARD',
                        'netqty' => '0', 'buyqty' => '50', 'buyavgprice' => '120.50',
                        'sellqty' => '50', 'sellavgprice' => '135.00', 'realised' => '725.00',
                    ],
                    [
                        'tradingsymbol' => 'BANKNIFTY_OPEN', 'exchange' => 'NFO',
                        'netqty' => '25', 'buyqty' => '25', 'sellqty' => '0',
                        'buyavgprice' => '100', 'sellavgprice' => '0', 'realised' => '0',
                    ],
                ],
            ], 200),
        ]);

        $rows = app(BrokerExecutionFetcher::class)
            ->fetchClosedPositions($this->user->id, CarbonImmutable::parse('2026-06-06'));

        $this->assertCount(1, $rows); // open position skipped
        $this->assertSame('NIFTY26JUN2419500CE', $rows[0]->symbolRaw);
        $this->assertSame('725.00', $rows[0]->realizedPnl);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'getPosition'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'loginByPassword'));
    }

    public function test_empty_position_book_returns_no_rows(): void
    {
        Http::fake([
            '*getPosition' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '', 'data' => null,
            ], 200),
        ]);

        $rows = app(BrokerExecutionFetcher::class)
            ->fetchClosedPositions($this->user->id, CarbonImmutable::parse('2026-06-06'));

        $this->assertSame([], $rows);
    }
}
