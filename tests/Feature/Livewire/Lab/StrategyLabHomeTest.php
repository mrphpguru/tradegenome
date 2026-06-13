<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Dataset\Models\MarketCandle;
use App\Livewire\Lab\StrategyLabHome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StrategyLabHomeTest extends TestCase
{
    use RefreshDatabase;

    private function seedCandles(): void
    {
        // a couple of NIFTY m1 candles so the coverage scanner reports data present
        foreach ([0, 1, 2] as $i) {
            MarketCandle::create([
                'instrument' => 'NIFTY',
                'segment' => 'nse_fo',
                'source' => 'smartapi_historical',
                'granularity' => 'm1',
                'contract_expiry' => '',
                'ts' => CarbonImmutable::parse('2026-05-14 09:15:00')->addMinutes($i),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => 1000,
            ]);
        }
    }

    public function test_home_renders_the_registry_with_coverage_and_expressibility_badges(): void
    {
        $this->actingAs(User::factory()->create());
        $this->artisan('lab:seed-strategies')->assertSuccessful();
        $this->seedCandles();

        Livewire::test(StrategyLabHome::class)
            ->assertOk()
            ->assertSee('Strategy Lab')
            ->assertSee('Total Strategies')   // summary cards
            ->assertSee('Active Forward Tests')
            ->assertSee('Ready to Deploy')    // operational section
            ->assertSee('Registry')           // moved lower
            ->assertSee('EMA Triple Trend')
            ->assertSee('RSI Mean-Revert')
            ->assertSee('VWAP Reclaim')
            ->assertSee('ORB 15m')
            ->assertSee('NatGas Trend')
            ->assertSee('DSL gap')            // ORB — unknown orb_high indicator
            ->assertSee('No data')            // NatGas — no NATURALGAS candles
            ->assertSee('Runnable')           // EMA/RSI/VWAP — NIFTY m1 candles present
            ->assertSee('Deploy');            // deployment is the primary action
    }

    public function test_full_page_renders_with_sidebar_link(): void
    {
        $this->actingAs(User::factory()->create());

        $response = $this->get(route('lab.home'));

        $response->assertOk();
        $response->assertSee(route('lab.home'));   // sidebar nav link target present in the layout
        $response->assertSee('Strategy Lab');
    }

    public function test_selection_toggles(): void
    {
        $this->actingAs(User::factory()->create());
        $this->artisan('lab:seed-strategies')->assertSuccessful();

        $id = \App\Domain\Validation\Models\StrategyDefinition::where('name', 'EMA Triple Trend')->value('id');

        Livewire::test(StrategyLabHome::class)
            ->call('toggle', $id)
            ->assertSet('selected.'.$id, true)
            ->call('toggle', $id)
            ->assertSet('selected.'.$id, false);
    }
}
