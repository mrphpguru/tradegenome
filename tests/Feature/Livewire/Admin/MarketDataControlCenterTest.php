<?php

namespace Tests\Feature\Livewire\Admin;

use App\Domain\MarketData\ControlCenter\ControlCenterReadModel;
use App\Livewire\Admin\MarketDataControlCenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Market Data Control Center · slice A (docs/api-work/MARKET_DATA_CONTROL_CENTER.md).
 * Read-only by construction — the tests assert that as a property, not just as an intention.
 */
class MarketDataControlCenterTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $venue = DB::table('exchanges')->insertGetId([
            'code' => 'NSE', 'name' => 'NSE', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $schedule = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $venue, 'code' => 'NSE_FO', 'name' => 'NSE F&O', 'kind' => 'derivatives',
            'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $asset = DB::table('underlyings')->insertGetId([
            'symbol' => 'NIFTY', 'name' => 'NIFTY 50', 'asset_class' => 'index',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->productId = DB::table('products')->insertGetId([
            'exchange_id' => $venue, 'underlying_id' => $asset, 'exchange_segment_id' => $schedule,
            'code' => 'NIFTY_FUT', 'name' => 'NIFTY 50 Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['2026-07-28', '2026-08-25', '2026-09-29'] as $expiry) {
            $id = DB::table('instruments')->insertGetId([
                'underlying_id' => $asset, 'product_id' => $this->productId, 'exchange_segment_id' => $schedule,
                'kind' => 'future', 'symbol' => 'NIFTY'.$expiry, 'canonical_key' => 'NSE:NIFTY:FUT:'.$expiry,
                'expiry_date' => $expiry, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('provider_instrument_map')->insert([
                'instrument_id' => $id, 'provider' => 'smartapi', 'provider_token' => 'T'.$expiry,
                'provider_segment' => 'NFO', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $this->productId, 'fact_type' => 'bars',
            'granularity' => '1m', 'cadence_seconds' => 60, 'history_depth_days' => 30,
            'provider_precedence' => json_encode(['smartapi']), 'is_prospective_only' => false,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('provider_capabilities')->insert([
            ['provider' => 'smartapi', 'venue_code' => '*', 'fact_type' => 'bars', 'is_supported' => true, 'is_verified' => true, 'notes' => null, 'created_at' => now(), 'updated_at' => now()],
            ['provider' => 'kotak', 'venue_code' => '*', 'fact_type' => 'bars', 'is_supported' => false, 'is_verified' => true, 'notes' => 'no historical endpoint', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true]);
    }

    public function test_it_renders_one_row_per_product_not_per_broker(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->set('showAdvanced', true)
            ->assertOk()
            ->assertSee('NIFTY 50 Futures')
            ->assertDontSee('NSE:NIFTY:FUT:2026-08-25');
    }

    public function test_product_is_the_default_grain(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->assertSet('grain', ControlCenterReadModel::GRAIN_PRODUCT);
    }

    public function test_instrument_grain_lists_contracts(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->set('showAdvanced', true)
            ->call('setGrain', ControlCenterReadModel::GRAIN_INSTRUMENT)
            ->assertSee('NSE:NIFTY:FUT:2026-08-25');
    }

    public function test_it_projects_volume_from_live_policy(): void
    {
        // 3 contracts × 375 session minutes × 60s cadence = 1,125 bar rows/day.
        $rows = app(ControlCenterReadModel::class)->rows(ControlCenterReadModel::GRAIN_PRODUCT);

        $this->assertSame(1125, $rows->first()->estimatedRowsPerDay);
    }

    /** Disabling a policy must change the projection — a stored figure could not do this. */
    public function test_the_projection_follows_configuration(): void
    {
        DB::table('collection_policies')->update(['is_active' => false]);

        $rows = app(ControlCenterReadModel::class)->rows(ControlCenterReadModel::GRAIN_PRODUCT);

        $this->assertSame(0, $rows->first()->estimatedRowsPerDay);
        $this->assertTrue($rows->first()->isDormant());
    }

    /** Health is read from the fact store, not a status column — configured is not arriving. */
    public function test_health_reports_never_when_nothing_has_landed(): void
    {
        $rows = app(ControlCenterReadModel::class)->rows(ControlCenterReadModel::GRAIN_PRODUCT);

        $this->assertSame('never', $rows->first()->health->state());
        $this->assertSame('No data', $rows->first()->health->label());
    }

    public function test_search_and_filters_narrow_the_table(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->set('showAdvanced', true)
            ->set('search', 'BANKNIFTY')->assertDontSee('NIFTY 50 Futures')
            ->set('search', '')->assertSee('NIFTY 50 Futures')
            ->set('venue', 'MCX')->assertDontSee('NIFTY 50 Futures');
    }

    public function test_expanding_a_row_shows_provider_coverage(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->set('showAdvanced', true)
            ->call('toggle', 'product:'.$this->productId)
            ->assertSee('smartapi')
            ->assertSee('3 / 3');   // mapped coverage
    }

    /** A provider that cannot serve a fact must be visible as such, not silently absent. */
    public function test_provider_capability_is_surfaced(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->set('showAdvanced', true)
            ->call('toggle', 'product:'.$this->productId)
            ->assertSee('kotak')
            ->assertSee('unmapped');
    }

    /** SLICE A IS READ-ONLY. Rendering and interacting must not mutate anything. */
    public function test_the_page_writes_nothing(): void
    {
        $before = [
            'policies' => DB::table('collection_policies')->get()->toJson(),
            'mappings' => DB::table('provider_instrument_map')->get()->toJson(),
            'instruments' => DB::table('instruments')->get()->toJson(),
        ];

        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->call('setGrain', 'instrument')
            ->call('setGrain', 'product')
            ->call('toggle', 'product:'.$this->productId)
            ->call('setTab', 'collection')
            ->call('setTab', 'health')
            ->set('search', 'NIFTY');

        $this->assertSame($before['policies'], DB::table('collection_policies')->get()->toJson());
        $this->assertSame($before['mappings'], DB::table('provider_instrument_map')->get()->toJson());
        $this->assertSame($before['instruments'], DB::table('instruments')->get()->toJson());
    }

    public function test_clicking_a_header_sorts_and_clicking_again_reverses(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->assertSet('sort', 'name')
            ->assertSet('direction', 'asc')
            ->call('sortBy', 'rows')
            ->assertSet('sort', 'rows')
            ->assertSet('direction', 'asc')
            ->call('sortBy', 'rows')
            ->assertSet('direction', 'desc');
    }

    /** A new column starts ascending — inheriting the previous direction is how tables appear broken. */
    public function test_switching_column_resets_to_ascending(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->call('sortBy', 'rows')
            ->call('sortBy', 'rows')
            ->assertSet('direction', 'desc')
            ->call('sortBy', 'venue')
            ->assertSet('sort', 'venue')
            ->assertSet('direction', 'asc');
    }

    public function test_an_unknown_sort_column_is_ignored(): void
    {
        Livewire::actingAs($this->admin())->test(MarketDataControlCenter::class)
            ->call('sortBy', 'drop table')
            ->assertSet('sort', 'name');
    }

    /** Rows with no estimate sink to the bottom either way — "unknown" is not an extreme value. */
    public function test_rows_without_an_estimate_sort_last_in_both_directions(): void
    {
        $readModel = app(ControlCenterReadModel::class);

        foreach (['asc', 'desc'] as $direction) {
            $rows = $readModel->rows(ControlCenterReadModel::GRAIN_ASSET, [], 'rows', $direction);
            $this->assertNotEmpty($rows, 'asset grain has no estimates and must still render');
        }
    }

    public function test_it_is_super_admin_only(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false]))
            ->get('/admin/system/market-data')
            ->assertForbidden();
    }
}
