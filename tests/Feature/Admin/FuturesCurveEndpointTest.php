<?php

namespace Tests\Feature\Admin;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

class FuturesCurveEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function seedData(): void
    {
        $now = CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata');
        CarbonImmutable::setTestNow($now);
        $candles = CandleSeriesFactory::uptrend(30, 100, 1, $now->subMinutes(5 * 29));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));

        // Two upcoming NIFTY futures so the curve has rows (the fake returns the seeded series for each).
        foreach (['NIFTY30JUN26FUT' => '2026-06-30', 'NIFTY28JUL26FUT' => '2026-07-28'] as $sym => $exp) {
            InstrumentMaster::create([
                'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => (string) crc32($sym),
                'symbol' => $sym, 'name' => 'NIFTY', 'instrument_type' => 'FUTIDX',
                'expiry_date' => $exp, 'is_active' => true,
            ]);
        }
    }

    public function test_returns_the_curve_with_basis(): void
    {
        $this->seedData();
        $this->actingAs(User::factory()->create());

        $res = $this->getJson(route('trader-cockpit.futures', ['symbol' => 'NIFTY']))->assertOk();

        $res->assertJsonStructure(['symbol', 'spot', 'contracts' => [['expiry', 'price', 'basis', 'basisPct', 'premium']]]);
        $this->assertSame('NIFTY', $res->json('symbol'));
        $this->assertCount(2, $res->json('contracts'));
        $this->assertSame('30 Jun 2026', $res->json('contracts.0.expiry'));
    }

    public function test_rejects_unknown_symbol(): void
    {
        $this->seedData();
        $this->actingAs(User::factory()->create());

        $this->getJson(route('trader-cockpit.futures', ['symbol' => 'HACKER']))->assertNotFound();
    }

    public function test_requires_authentication(): void
    {
        $this->get(route('trader-cockpit.futures', ['symbol' => 'NIFTY']))->assertRedirect();
    }
}
