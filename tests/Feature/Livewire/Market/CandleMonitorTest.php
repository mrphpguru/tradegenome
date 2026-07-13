<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\Dataset\Models\MarketCandle;
use App\Livewire\Market\CandleMonitor;
use App\Livewire\Market\OpsCenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CandleMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitor_renders_all_watch_instruments(): void
    {
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => CarbonImmutable::now()->subMinutes(2),
            'open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => 0,
        ]);

        Livewire::actingAs(User::factory()->create())->test(CandleMonitor::class)
            ->assertOk()
            ->assertSeeText('Candle Capture Monitor')
            ->assertSeeText('NIFTY')
            ->assertSeeText('CRUDEOIL')
            ->assertSeeText('SENSEX');
    }

    public function test_sync_now_sets_a_flash_message_without_throwing(): void
    {
        Http::fake(['*' => Http::response([], 200)]); // no real SmartAPI network in tests

        Livewire::actingAs(User::factory()->create())->test(CandleMonitor::class)
            ->call('syncNow')
            ->assertSet('flash', fn ($v) => $v !== null);
    }

    public function test_ops_center_landing_lists_the_surfaces(): void
    {
        Http::fake(['*' => Http::response(['connected' => false], 200)]);

        Livewire::actingAs(User::factory()->create())->test(OpsCenter::class)
            ->assertOk()
            ->assertSeeText('Operations Center')
            ->assertSeeText('Option Chain Monitor')
            ->assertSeeText('Candle Capture Monitor')
            ->assertSeeText('Repair Center')
            ->assertSeeText('Feed Status');
    }

    public function test_full_pages_render_with_the_nav(): void
    {
        Http::fake(['*' => Http::response(['connected' => false], 200)]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('market-data.ops'))
            ->assertOk()->assertSeeText('Operations Center');

        $this->actingAs($user)->get(route('market-data.candles'))
            ->assertOk()->assertSeeText('Candle Capture Monitor');
    }
}
