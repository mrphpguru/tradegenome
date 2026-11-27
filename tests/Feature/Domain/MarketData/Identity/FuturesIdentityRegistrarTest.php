<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\FuturesIdentityRegistrar;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Slice 01, step 2 (docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md) — the identity plane populates
 * from the provider scrip master, and the frozen domain model's rules hold on real rows.
 */
class FuturesIdentityRegistrarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['marketdata.futures' => [
            'contracts' => 3,
            'assets' => [
                ['symbol' => 'NIFTY', 'name' => 'NIFTY 50', 'asset_class' => 'index',
                    'venue' => 'NSE', 'schedule' => 'NSE_FO', 'master' => ['exchange' => 'NFO', 'type' => 'FUTIDX']],
            ],
            'venues' => ['NSE' => ['name' => 'NSE', 'country' => 'IN', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'market_group' => 'india']],
            'schedules' => ['NSE_FO' => ['venue' => 'NSE', 'name' => 'NSE F&O', 'open' => '09:15', 'close' => '15:30']],
            'capabilities' => ['tradeable', 'bars', 'quotes', 'open_interest'],
        ]]);
    }

    private function contract(string $expiry, string $token, string $source = 'smartapi', string $exchange = 'NFO'): void
    {
        InstrumentMaster::create([
            'source' => $source, 'exchange' => $exchange, 'instrument_token' => $token,
            'symbol' => 'NIFTY'.$expiry.'FUT', 'name' => 'NIFTY', 'instrument_type' => 'FUTIDX',
            'expiry_date' => $expiry, 'lot_size' => 65, 'is_active' => true,
        ]);
    }

    private function seedMaster(): void
    {
        $this->contract('2026-07-28', 'T1');
        $this->contract('2026-08-25', 'T2');
        $this->contract('2026-09-29', 'T3');
        $this->contract('2026-10-27', 'T4');   // 4th — beyond the configured 3, must be ignored
    }

    public function test_it_registers_the_identity_chain_from_the_scrip_master(): void
    {
        $this->seedMaster();

        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(1, $counts['venues']);
        $this->assertSame(1, $counts['assets']);
        $this->assertSame(1, $counts['products']);
        $this->assertSame(3, $counts['instruments'], 'only the nearest 3 contracts are registered');

        $asset = Underlying::firstWhere('symbol', 'NIFTY');
        $product = Product::firstWhere('code', 'NIFTY_FUT');
        $instrument = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:20260728');

        $this->assertSame('index', $asset->asset_class);
        $this->assertSame('future', $product->kind);
        $this->assertSame($asset->id, $product->underlying_id);
        $this->assertSame($product->id, $instrument->product_id);
        $this->assertSame(65, $instrument->lot_size);
    }

    /**
     * An asset is the global economic thing — one NIFTY, however it is classified. The seed must
     * REUSE an existing row for the same symbol rather than creating a second one under a different
     * asset_class, which is how prod ended up with two NIFTY Bank assets (TG-A-000002 and
     * TG-A-000023): the older identity plane said `index`, the seed said `index_basket`, and
     * UNIQUE(symbol, asset_class) read them as different assets.
     */
    public function test_an_existing_asset_is_reused_not_duplicated(): void
    {
        $this->seedMaster();

        $existing = DB::table('underlyings')->insertGetId([
            'symbol' => 'NIFTY', 'name' => 'NIFTY 50', 'asset_class' => 'index',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(0, $counts['assets'], 'the existing asset is reused');
        $this->assertSame(1, Underlying::where('symbol', 'NIFTY')->count(), 'exactly one NIFTY');
        $this->assertSame($existing, (int) Product::firstWhere('code', 'NIFTY_FUT')->underlying_id);
    }

    /** The asset is GLOBAL — it carries no venue linkage, so one GOLD can span MCX and COMEX. */
    public function test_the_asset_is_venue_free(): void
    {
        $this->seedMaster();
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertNull(Underlying::firstWhere('symbol', 'NIFTY')->exchange_segment_id);
    }

    /** Capability is DECLARED on the product and resolved onto each instrument — never inferred. */
    public function test_capabilities_are_declared_at_product_and_resolved_per_instrument(): void
    {
        $this->seedMaster();
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $product = Product::firstWhere('code', 'NIFTY_FUT');
        $this->assertEqualsCanonicalizing(
            ['tradeable', 'bars', 'quotes', 'open_interest'],
            $product->capabilities()
        );

        // open_interest is the capability that justifies this slice polling quotes as well as bars.
        $instrument = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:20260825');
        $this->assertDatabaseHas('instrument_capabilities', [
            'instrument_id' => $instrument->id, 'capability' => 'open_interest',
        ]);
        $this->assertSame(4, DB::table('instrument_capabilities')->where('instrument_id', $instrument->id)->count());
    }

    /** Broker symbology exists in exactly one table, and only for providers that list the contract. */
    public function test_provider_symbology_is_confined_to_the_mapping_table(): void
    {
        $this->seedMaster();
        $this->contract('2026-07-28', 'K1', 'kotak', 'nse_fo');   // only the front month on Kotak

        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $front = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:20260728');
        $next = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:20260825');

        $this->assertDatabaseHas('provider_instrument_map', ['instrument_id' => $front->id, 'provider' => 'smartapi', 'provider_token' => 'T1']);
        $this->assertDatabaseHas('provider_instrument_map', ['instrument_id' => $front->id, 'provider' => 'kotak', 'provider_token' => 'K1']);

        // A provider that doesn't list it simply has no row — that is how "can't serve this" is said.
        $this->assertDatabaseMissing('provider_instrument_map', ['instrument_id' => $next->id, 'provider' => 'kotak']);

        // The instrument itself carries no broker token or segment.
        $this->assertArrayNotHasKey('provider_token', $front->getAttributes());
    }

    /** As-of is explicit: an expired contract is not registered, and the window moves with the date. */
    public function test_as_of_controls_which_contracts_are_registered(): void
    {
        $this->seedMaster();

        // After the July expiry, the nearest three are AUG, SEP, OCT — JUL is gone.
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-08-01'));

        $this->assertDatabaseMissing('instruments', ['canonical_key' => 'NSE:NIFTY:FUT:20260728']);
        $this->assertDatabaseHas('instruments', ['canonical_key' => 'NSE:NIFTY:FUT:20261027']);
    }

    /**
     * A provider token identifies exactly one instrument and the table enforces that. When an older
     * bootstrap has already claimed a contract's token for a DERIVED series — which the P1 identity
     * migration did for continuous futures — the seed must skip and report, not abort the run and
     * not silently steal the mapping.
     */
    public function test_a_token_already_claimed_by_another_instrument_is_skipped_not_fatal(): void
    {
        $this->seedMaster();

        $squatter = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'exchange_segment_id' => 1, 'kind' => 'continuous_future',
            'symbol' => 'NIFTY-continuous', 'canonical_key' => 'NSE_FO|NIFTY|continuous',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $squatter, 'provider' => 'smartapi', 'provider_token' => 'T1',
            'provider_symbol' => 'NIFTY2026-07-28FUT', 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(1, $counts['conflicts']);
        $this->assertSame(3, $counts['instruments'], 'the run completes — identity is still registered');

        // The existing mapping is untouched; the dated contract simply has none for that provider.
        $this->assertSame($squatter, (int) DB::table('provider_instrument_map')
            ->where('provider_token', 'T1')->value('instrument_id'));
    }

    public function test_it_is_idempotent(): void
    {
        $this->seedMaster();
        $registrar = app(FuturesIdentityRegistrar::class);

        $registrar->register(CarbonImmutable::parse('2026-07-20'));
        $second = $registrar->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(0, $second['instruments']);
        $this->assertSame(0, $second['assets']);
        $this->assertSame(0, $second['capabilities']);
        $this->assertSame(0, $second['mappings']);
        $this->assertSame(3, Instrument::where('kind', 'future')->count());  // the three contracts; the registrar also ensures the underlying's index instrument
    }

    public function test_registrar_rekeys_iso_date_in_place_without_new_id(): void
    {
        $this->seedMaster();
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $instrument = Instrument::firstWhere('canonical_key', 'NSE:NIFTY:FUT:20260728');
        $this->assertNotNull($instrument);
        // Simulate pre-I-2 production key still on the row.
        $instrument->update(['canonical_key' => 'NSE:NIFTY:FUT:2026-07-28']);
        $id = $instrument->id;

        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(3, Instrument::where('kind', 'future')->count());  // the three contracts; the registrar also ensures the underlying's index instrument
        $this->assertSame($id, Instrument::where('canonical_key', 'NSE:NIFTY:FUT:20260728')->value('id'));
        $this->assertSame(0, Instrument::where('canonical_key', 'NSE:NIFTY:FUT:2026-07-28')->count());
    }

    public function test_dry_run_reports_the_plan_and_writes_nothing(): void
    {
        $this->seedMaster();

        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'), dryRun: true);

        $this->assertSame(3, $counts['instruments'], 'the plan is real work, not an estimate');
        $this->assertSame(0, Instrument::count());
        $this->assertSame(0, Underlying::count());
    }

    public function test_an_asset_with_no_listed_contracts_is_reported_not_fatal(): void
    {
        // No scrip-master rows at all.
        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(1, $counts['skipped']);
        $this->assertSame(0, $counts['instruments']);
        $this->assertSame(1, $counts['assets'], 'identity for the asset still exists — only contracts are missing');
    }

    /** Brokers reuse a token after its contract expires (27 Nov 2026): the expired holder lets go, the new contract gets it. */
    public function test_a_token_held_by_an_expired_contract_is_released_to_the_new_one(): void
    {
        $this->seedMaster();
        $old = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'exchange_segment_id' => 1, 'kind' => 'future', 'symbol' => 'NIFTY30JUN26FUT',
            'canonical_key' => 'NSE:NIFTY:FUT:20260630', 'expiry_date' => '2026-06-30',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $old, 'provider' => 'smartapi', 'provider_token' => 'T1',
            'provider_symbol' => 'NIFTY30JUN26FUT', 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $counts = app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));

        $this->assertSame(0, $counts['conflicts']);
        $this->assertNotSame($old, (int) DB::table('provider_instrument_map')->where('provider', 'smartapi')->where('provider_token', 'T1')->value('instrument_id'));
        $this->assertDatabaseHas('provider_instrument_map', ['instrument_id' => $old, 'provider_token' => 'T1@expired:2026-06-30', 'is_active' => false]);
    }

    /** Owner 27 Nov 2026: a futures market added on the control panel rolls its contracts by itself, no config edit. */
    public function test_a_futures_market_added_on_the_control_panel_gets_its_new_contracts_daily(): void
    {
        $this->seedMaster();
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));   // NSE venue + schedule exist
        $nse = DB::table('exchanges')->where('code', 'NSE')->value('id');
        $seg = DB::table('exchange_segments')->where('code', 'NSE_FO')->value('id');
        $u = DB::table('underlyings')->insertGetId(['symbol' => 'RELIANCE', 'name' => 'Reliance', 'asset_class' => 'equity',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('products')->insertGetId(['exchange_id' => $nse, 'underlying_id' => $u, 'exchange_segment_id' => $seg,
            'code' => 'RELIANCE_FUT', 'name' => 'Reliance Futures', 'kind' => 'future', 'quote_currency' => 'INR',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('collection_policies')->insert(['scope_type' => 'product', 'scope_id' => $product, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => 60, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['2026-08-27' => 'R1', '2026-09-24' => 'R2'] as $expiry => $token) {
            InstrumentMaster::create(['source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => $token,
                'symbol' => 'RELIANCE'.$expiry.'FUT', 'name' => 'RELIANCE', 'instrument_type' => 'FUTSTK',
                'expiry_date' => $expiry, 'lot_size' => 500, 'is_active' => true]);
        }

        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'), createPolicies: false);

        $this->assertSame(['2026-08-27', '2026-09-24'], Instrument::query()->where('product_id', $product)
            ->orderBy('expiry_date')->pluck('expiry_date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
    }

    /** The Feed Guard's view of the roll: the job ran today, and every collected market has its nearest contracts. */
    public function test_roll_health_names_a_missed_run_and_a_contract_not_registered(): void
    {
        $this->seedMaster();
        app(FuturesIdentityRegistrar::class)->register(CarbonImmutable::parse('2026-07-20'));
        DB::table('collection_policies')->insert(['scope_type' => 'product', 'scope_id' => Product::firstWhere('code', 'NIFTY_FUT')->id,
            'fact_type' => 'quotes', 'cadence_seconds' => 60, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);   // collected on the panel
        $health = app(\App\Domain\MarketData\Services\ContractRollHealth::class);
        $now = CarbonImmutable::parse('2026-07-21 04:00', 'UTC');   // Tuesday 09:30 IST

        $h = $health->snapshot($now);
        $this->assertTrue($h['registrar']['missed'], 'no run recorded today');
        $this->assertSame([], $h['futures']);

        \Illuminate\Support\Carbon::setTestNow($now);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('market:seed-futures-identity', ['--no-policies' => true, '--as-of' => '2026-07-21']));
        Instrument::query()->where('canonical_key', 'NSE:NIFTY:FUT:20260929')->update(['is_active' => false]);
        $h = $health->snapshot($now);
        $this->assertFalse($h['registrar']['missed']);
        $this->assertSame([['market' => 'NSE NIFTY', 'expiry' => '2026-09-29', 'why' => 'not registered']], $h['futures']);
        \Illuminate\Support\Carbon::setTestNow();
    }
}
