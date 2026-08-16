<?php

namespace Tests\Feature\Livewire\Market;

use App\Livewire\Market\CandleMonitor;
use App\Livewire\Market\OpsCenter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

class CandleMonitorTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    /**
     * The monitor lists whatever COLLECTION authorises — not a fixed roster.
     *
     * It used to render a hardcoded nine, so an onboarded market was collected but never shown,
     * and the monitor looked healthy about a universe it did not include.
     */
    public function test_monitor_renders_the_collecting_instruments(): void
    {
        $this->seedCollecting('NIFTY');
        $this->seedCollecting('BANKNIFTY');

        Livewire::actingAs(User::factory()->create())->test(CandleMonitor::class)
            ->assertOk()
            ->assertSeeText('Candle Capture Monitor')
            ->assertSeeText('NIFTY')
            ->assertSeeText('BANKNIFTY');
    }

    /** A canonical instrument with an active bars policy — i.e. a market being collected. */
    private function seedCollecting(string $symbol, string $assetClass = 'index'): void
    {
        $instrument = $this->seedCanonicalInstrument($symbol);
        DB::table('underlyings')->where('id', $instrument->underlying_id)->update(['asset_class' => $assetClass]);

        $productId = DB::table('products')->insertGetId([
            'exchange_id' => DB::table('exchange_segments')->where('id', $instrument->exchange_segment_id)->value('exchange_id'),
            'exchange_segment_id' => $instrument->exchange_segment_id,
            'underlying_id' => $instrument->underlying_id,
            'code' => $symbol.'_IDX', 'name' => $symbol, 'kind' => 'index',
            'quote_currency' => 'INR', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $productId, 'fact_type' => 'bars',
            'granularity' => 'm1', 'provider_precedence' => json_encode(['smartapi']),
            'is_active' => true, 'live_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('instrument_bars')->insert([
            'instrument_id' => $instrument->id, 'granularity' => 'm1',
            'ts_utc' => CarbonImmutable::now('UTC')->subMinutes(2)->format('Y-m-d H:i:s'),
            'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
            'volume' => 0, 'provider' => 'smartapi', 'grade' => 0, 'revision' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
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
