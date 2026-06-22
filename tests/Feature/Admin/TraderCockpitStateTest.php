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

    public function test_liquidity_fields_are_engine_powered_for_a_trending_market(): void
    {
        $this->seedProvider('uptrend', 30);
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Next Thing To Watch')             // LE section renamed + wired
            ->assertSee('Liquidity Map')                    // LE map section present
            ->assertDontSee('24,920')                       // old hardcoded map level gone
            ->assertDontSee('24,700');                       // old hardcoded swept level gone
    }

    public function test_evaluates_against_the_last_candle_when_the_market_is_closed(): void
    {
        // Candles end Friday 15:25; "now" is the following Monday pre-open (market closed).
        $friday = CarbonImmutable::create(2026, 6, 19, 15, 25, 0, 'Asia/Kolkata');
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 6, 22, 9, 0, 0, 'Asia/Kolkata'));
        $candles = CandleSeriesFactory::uptrend(30, 100, 1, $friday->subMinutes(5 * 29));
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('As of 19 Jun 2026 15:25')   // evaluation timestamp from the last candle
            ->assertSee('Pullback Continuation')        // evaluated fresh at the last candle, not STALE
            ->assertDontSee('No active setup');
    }

    public function test_instrument_picker_drives_the_selected_symbol(): void
    {
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider([]));
        $this->actingAs(User::factory()->create());

        // The header reflects the chosen instrument (NATURALGAS only shows there when selected).
        $this->get(route('trader-cockpit', ['symbol' => 'NATURALGAS']))
            ->assertOk()
            ->assertSee('NATURALGAS');

        // An unknown symbol falls back to NIFTY (allow-list guard).
        $this->get(route('trader-cockpit', ['symbol' => 'HACKER']))
            ->assertOk()
            ->assertSee('NIFTY')
            ->assertDontSee('HACKER');
    }

    public function test_current_opportunity_degrades_honestly_without_data(): void
    {
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider([]));
        $this->actingAs(User::factory()->create());

        $this->get(route('trader-cockpit'))
            ->assertOk()
            ->assertSee('Not enough data yet')               // MSE/OE honest degrade
            ->assertSee('In open space')                     // LE market-context fallback
            ->assertSee('No significant liquidity nearby');  // LE barrier/map/event fallback
    }
}
