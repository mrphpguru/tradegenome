<?php

namespace Tests\Feature\Admin;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\TestCase;

/**
 * MSE-1A Step 10 · the Trader's Cockpit Current Opportunity card reads its market
 * state from MarketStateEngine through MarketStatePresenter — no hardcoded
 * "Environment" string.
 */
class TraderCockpitStateTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Seed the candle provider with a shape whose last bar lands at "now". */
    private function seedProvider(string $shape, int $bars): void
    {
        $now = CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata');
        CarbonImmutable::setTestNow($now);

        $candles = CandleSeriesFactory::$shape($bars, 100, 1, $now->subMinutes(5 * ($bars - 1)));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    public function test_current_opportunity_shows_trend_day_up_for_a_trending_market(): void
    {
        $this->seedProvider('uptrend', 30);
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Trend Day Up')
            ->assertSee('High')                       // confidence tier from MSE
            ->assertSee('Directional efficiency')      // a contributor = MSE evidence
            ->assertDontSee('Trend aligned');          // old hardcoded contributor gone
    }

    public function test_current_opportunity_shows_oe_fields_for_a_trending_market(): void
    {
        $this->seedProvider('uptrend', 30);
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Pullback Continuation')          // OE opportunity name + pattern
            ->assertSee('established up-trend')             // OE thesis (factual)
            ->assertSee('Active')                           // OE lifecycle stage
            ->assertSee('Not enough data yet')              // reliability — acting user has no record
            ->assertDontSee('Morning breakout retested')    // old hardcoded evidence gone
            ->assertDontSee('71% (84)');                    // old hardcoded reliability gone
    }

    public function test_current_opportunity_shows_range_day_for_a_range_market(): void
    {
        $this->seedProvider('range', 32);
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Range Day');
    }

    public function test_current_opportunity_degrades_honestly_without_data(): void
    {
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider([]));
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Not enough data yet');
    }
}
