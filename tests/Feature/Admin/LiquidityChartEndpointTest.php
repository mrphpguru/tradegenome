<?php

namespace Tests\Feature\Admin;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

class LiquidityChartEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function seedCandles(): void
    {
        $now = CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata');
        CarbonImmutable::setTestNow($now);
        $candles = CandleSeriesFactory::uptrend(40, 100, 1, $now->subMinutes(5 * 39));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    public function test_returns_candles_and_levels_for_a_known_symbol(): void
    {
        $this->seedCandles();
        $this->actingAs(User::factory()->create());

        $res = $this->getJson(route('trader-cockpit.liquidity', ['symbol' => 'NIFTY']))->assertOk();

        $res->assertJsonStructure([
            'instrument', 'currentPrice',
            'candles' => [['time', 'open', 'high', 'low', 'close']],
            'levels' => [['price', 'title', 'label', 'color', 'width', 'swept']],
            'swings',
        ]);
        $this->assertSame('NIFTY', $res->json('instrument'));
        $this->assertNotEmpty($res->json('candles'));
        $this->assertIsArray($res->json('swings'));
    }

    public function test_rejects_an_unknown_symbol(): void
    {
        $this->seedCandles();
        $this->actingAs(User::factory()->create());

        $this->getJson(route('trader-cockpit.liquidity', ['symbol' => 'HACKER']))->assertNotFound();
    }

    public function test_requires_authentication(): void
    {
        // A web (non-JSON) request to the guarded route redirects an unauthenticated user to login.
        $this->get(route('trader-cockpit.liquidity', ['symbol' => 'NIFTY']))->assertRedirect();
    }
}
