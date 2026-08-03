<?php

namespace Tests\Feature\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\ControlCenter\MarketUniverseService;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Selective universe: collection_policies drive capture; OFF never deletes identities/facts.
 * Legacy config fallback is opt-in only — never inferred from zero active policies.
 */
class MarketUniverseCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_dabur_never_materializes_without_onboard_or_history(): void
    {
        DB::table('instrument_master')->insert([
            'source' => 'smartapi',
            'exchange' => 'BFO',
            'instrument_token' => '854617',
            'symbol' => 'DABUR26SEP470PE',
            'name' => 'DABUR',
            'instrument_type' => 'OPTSTK',
            'expiry_date' => '2026-09-24',
            'strike_price' => 470,
            'option_type' => 'PE',
            'lot_size' => 1250,
            'tick_size' => 5,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $universe = app(MarketUniverseService::class);
        $universe->seedFromCaptureConfig(['nifty', 'nse', 'nse_sa', 'mcx']);

        $this->assertDatabaseMissing('underlyings', ['symbol' => 'DABUR']);
        $this->assertDatabaseMissing('products', ['code' => 'DABUR_OPT']);
        $this->assertSame(0, DB::table('instruments')->where('symbol', 'like', 'DABUR%')->count());
        $this->assertFalse(
            collect(app(ActiveCollectionCatalog::class)->optionChainSpecs())
                ->contains(fn ($s) => ($s['name'] ?? '') === 'DABUR')
        );
    }

    public function test_seed_enables_scheduled_sessions_and_disables_stock_sessions(): void
    {
        app(MarketUniverseService::class)->seedFromCaptureConfig(['nifty', 'nse', 'nse_sa', 'mcx']);

        $catalog = app(ActiveCollectionCatalog::class);
        $collecting = $catalog->collectingOptionUnderlyingNames();

        $this->assertContains('NIFTY', $collecting);
        $this->assertContains('NATURALGAS', $collecting);
        $this->assertNotContains('RELIANCE', $collecting);
        $this->assertNotContains('TCS', $collecting);

        $this->assertDatabaseHas('products', ['code' => 'RELIANCE_OPT', 'kind' => 'option']);
        $relianceProductId = (int) DB::table('products')->where('code', 'RELIANCE_OPT')->value('id');
        $this->assertDatabaseHas('collection_policies', [
            'scope_type' => 'product',
            'scope_id' => $relianceProductId,
            'fact_type' => 'option_chain',
            'is_active' => 0,
        ]);
    }

    public function test_nifty_on_then_off_stops_collection_keeps_history_identity(): void
    {
        $user = User::factory()->create();
        $universe = app(MarketUniverseService::class);
        $universe->seedFromCaptureConfig(['nifty']);

        $assetId = (int) DB::table('underlyings')->where('symbol', 'NIFTY')->value('id');
        $productId = (int) DB::table('products')->where('code', 'NIFTY_OPT')->value('id');

        $instrumentId = DB::table('instruments')->insertGetId([
            'underlying_id' => $assetId,
            'product_id' => $productId,
            'exchange_segment_id' => DB::table('exchange_segments')->value('id'),
            'kind' => Instrument::KIND_OPTION,
            'symbol' => 'NIFTY24000CE',
            'canonical_key' => 'NSE:NIFTY:OPT:20260804:24000:CE',
            'expiry_date' => '2026-08-04',
            'strike' => 24000,
            'option_type' => 'CE',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $captureId = DB::table('option_chain_captures')->insertGetId([
            'underlying' => 'NIFTY',
            'exchange' => 'nse_fo',
            'expiry_date' => '2026-08-04',
            'captured_at' => now()->subHour(),
            'status' => 'ok',
            'source' => 'kotak',
            'leg_count' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertContains('NIFTY', app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames());

        $universe->setMarketCollecting($assetId, false, $user->id, 'test off');

        $this->assertNotContains('NIFTY', app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames());
        $this->assertDatabaseHas('instruments', ['id' => $instrumentId, 'is_active' => 1]);
        $this->assertDatabaseHas('option_chain_captures', ['id' => $captureId, 'underlying' => 'NIFTY']);
        $this->assertDatabaseHas('collection_policies', [
            'scope_id' => $productId,
            'fact_type' => 'option_chain',
            'is_active' => 0,
        ]);
    }

    public function test_all_option_policies_off_means_zero_collection_even_with_config_and_legacy_flag(): void
    {
        $user = User::factory()->create();
        $universe = app(MarketUniverseService::class);
        $universe->seedFromCaptureConfig(['nifty', 'nse', 'nse_sa', 'mcx']);

        config(['marketdata.capture.legacy_config_fallback' => true]);

        foreach (DB::table('underlyings')->pluck('id') as $assetId) {
            $universe->setMarketCollecting((int) $assetId, false, $user->id, 'all off');
        }

        $catalog = app(ActiveCollectionCatalog::class);
        $this->assertTrue($catalog->hasAnyOptionChainPolicies());
        $this->assertFalse($catalog->shouldUseLegacyConfigFallback());
        $this->assertSame([], $catalog->optionChainSpecs());
        $this->assertSame([], $catalog->collectingOptionUnderlyingNames());
    }

    public function test_legacy_config_fallback_requires_explicit_flag_and_zero_policy_rows(): void
    {
        config(['marketdata.capture.legacy_config_fallback' => false]);
        $catalog = app(ActiveCollectionCatalog::class);
        $this->assertFalse($catalog->shouldUseLegacyConfigFallback());
        $this->assertSame([], $catalog->optionChainSpecs('nifty'));

        config(['marketdata.capture.legacy_config_fallback' => true]);
        $this->assertTrue($catalog->shouldUseLegacyConfigFallback());
        $this->assertTrue(collect($catalog->optionChainSpecs('nifty'))->contains(fn ($s) => ($s['name'] ?? '') === 'NIFTY'));

        app(MarketUniverseService::class)->seedFromCaptureConfig(['nifty']);
        // Policies exist (even if we turn them off) — flag must not resurrect config.
        $assetId = (int) DB::table('underlyings')->where('symbol', 'NIFTY')->value('id');
        app(MarketUniverseService::class)->setMarketCollecting($assetId, false, User::factory()->create()->id);
        $this->assertFalse($catalog->shouldUseLegacyConfigFallback());
        $this->assertSame([], $catalog->optionChainSpecs());
    }

    public function test_config_cache_clear_does_not_change_seeded_universe(): void
    {
        app(MarketUniverseService::class)->seedFromCaptureConfig(['nifty']);
        $before = app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames();
        $this->assertContains('NIFTY', $before);

        Artisan::call('config:clear');

        $after = app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames();
        $this->assertSame($before, $after);
    }

    public function test_provider_precedence_is_metadata_not_enablement(): void
    {
        app(MarketUniverseService::class)->seedFromCaptureConfig(['nifty']);
        $productId = (int) DB::table('products')->where('code', 'NIFTY_OPT')->value('id');

        DB::table('collection_policies')
            ->where('scope_id', $productId)
            ->where('fact_type', 'option_chain')
            ->update([
                'provider_precedence' => json_encode(['broken-provider', 'kotak']),
                'updated_at' => now(),
            ]);

        $this->assertContains('NIFTY', app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames());

        DB::table('collection_policies')
            ->where('scope_id', $productId)
            ->where('fact_type', 'option_chain')
            ->update(['is_active' => false, 'live_enabled' => false, 'updated_at' => now()]);

        $this->assertNotContains('NIFTY', app(ActiveCollectionCatalog::class)->collectingOptionUnderlyingNames());
    }
}
