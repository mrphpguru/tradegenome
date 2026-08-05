<?php

namespace Tests\Feature\Livewire\Market\Detail;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\FakeMarketDataProvider;
use App\Livewire\Market\Detail\MarketChart;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MarketChartTest extends TestCase
{
    use RefreshDatabase;

    private function seedChart(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-22 06:00:00'));
        $this->actingAs(User::factory()->create());

        OptionChainCapture::create([
            'underlying' => 'TCHART', 'exchange' => 'nse_fo',
            'expiry_date' => CarbonImmutable::now()->addDays(7)->toDateString(),
            'captured_at' => CarbonImmutable::now()->subMinutes(2),
            'future_ref' => 100, 'atm_strike' => 100, 'leg_count' => 2,
            'status' => 'ok', 'source' => 'kotak',
        ]);

        $candles = [];
        for ($i = 6; $i >= 1; $i--) {
            $candles[] = new Candle(CarbonImmutable::now()->subMinutes($i * 5), '100', '101', '99', (string) (100 + $i), '1000');
        }
        $this->app->instance(MarketDataProvider::class, new FakeMarketDataProvider($candles));
    }

    public function test_renders_the_chart_panel_and_timeframes(): void
    {
        $this->seedChart();

        Livewire::test(MarketChart::class, ['symbol' => 'TCHART'])
            ->assertOk()
            ->assertSet('timeframe', 'm15')
            ->assertSee('Chart')
            ->assertSeeHtml('marketDetailChart');
    }

    public function test_reloads_when_the_page_timeframe_changes(): void
    {
        $this->seedChart();

        // The chart consumes the page's timeframe (PD-1) — no selector of its own.
        Livewire::test(MarketChart::class, ['symbol' => 'TCHART', 'timeframe' => 'm15'])
            ->dispatch('page-timeframe-changed', timeframe: 'm15')
            ->assertSet('timeframe', 'm15')
            ->assertDispatched('chart-reload');
    }

    public function test_tick_dispatches_the_tail_when_data_exists(): void
    {
        $this->seedChart();

        Livewire::test(MarketChart::class, ['symbol' => 'TCHART'])
            ->call('tick')
            ->assertDispatched('chart-tick');
    }
}
