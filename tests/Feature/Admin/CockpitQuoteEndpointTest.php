<?php

namespace Tests\Feature\Admin;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

class CockpitQuoteEndpointTest extends TestCase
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
        $candles = CandleSeriesFactory::uptrend(30, 100, 1, $now->subMinutes(5 * 29));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    public function test_returns_spot_and_change_for_a_known_symbol(): void
    {
        $this->seedCandles();
        $this->actingAs(User::factory()->create());

        $res = $this->getJson(route('trader-cockpit.quote', ['symbol' => 'NIFTY']))->assertOk();

        $res->assertJsonStructure(['symbol', 'spot', 'future', 'change', 'pctChange', 'asOf']);
        $this->assertSame('NIFTY', $res->json('symbol'));
        $this->assertIsNumeric($res->json('spot'));
    }

    public function test_rejects_an_unknown_symbol(): void
    {
        $this->seedCandles();
        $this->actingAs(User::factory()->create());

        $this->getJson(route('trader-cockpit.quote', ['symbol' => 'HACKER']))->assertNotFound();
    }

    public function test_requires_authentication(): void
    {
        $this->get(route('trader-cockpit.quote', ['symbol' => 'NIFTY']))->assertRedirect();
    }
}
