<?php

namespace Tests\Feature\Domain\MarketData\Onboard;

use App\Domain\MarketData\Onboard\CatalogueSuggestQuery;
use App\Domain\MarketData\Onboard\MarketOnboardRequest;
use App\Domain\MarketData\Onboard\MarketOnboardService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketOnboardServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-07-20 10:00:00', 'UTC'));  // the fixtures' contracts expire Aug–Sep 2026: the catalogue keeps only unexpired ones

        // ACC equity cash + futures + options in catalogue
        foreach ([
            ['symbol' => 'ACC-EQ', 'name' => 'ACC', 'exchange' => 'NSE', 'instrument_type' => 'EQ', 'expiry_date' => null, 'token' => '1001'],
            ['symbol' => 'ACC26AUG26FUT', 'name' => 'ACC', 'exchange' => 'NFO', 'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-28', 'token' => '1002'],
            ['symbol' => 'ACC26SEP26FUT', 'name' => 'ACC', 'exchange' => 'NFO', 'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-09-24', 'token' => '1003'],
            ['symbol' => 'ACC28AUG26C2000', 'name' => 'ACC', 'exchange' => 'NFO', 'instrument_type' => 'OPTSTK', 'expiry_date' => '2026-08-28', 'token' => '1004'],
        ] as $row) {
            DB::table('instrument_master')->insert([
                'source' => 'smartapi',
                'exchange' => $row['exchange'],
                'instrument_token' => $row['token'],
                'symbol' => $row['symbol'],
                'name' => $row['name'],
                'instrument_type' => $row['instrument_type'],
                'expiry_date' => $row['expiry_date'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // CRUDEOIL commodity
        foreach ([
            ['symbol' => 'CRUDEOIL26AUGFUT', 'name' => 'CRUDEOIL', 'exchange' => 'MCX', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-08-19', 'token' => '2001'],
            ['symbol' => 'CRUDEOIL26SEPFUT', 'name' => 'CRUDEOIL', 'exchange' => 'MCX', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-09-18', 'token' => '2002'],
        ] as $row) {
            DB::table('instrument_master')->insert([
                'source' => 'smartapi',
                'exchange' => $row['exchange'],
                'instrument_token' => $row['token'],
                'symbol' => $row['symbol'],
                'name' => $row['name'],
                'instrument_type' => $row['instrument_type'],
                'expiry_date' => $row['expiry_date'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // NIFTYIT index family
        DB::table('instrument_master')->insert([
            'source' => 'smartapi',
            'exchange' => 'NSE',
            'instrument_token' => '3001',
            'symbol' => 'NIFTYIT',
            'name' => 'NIFTYIT',
            'instrument_type' => 'INDEX',
            'expiry_date' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('instrument_master')->insert([
            'source' => 'smartapi',
            'exchange' => 'NFO',
            'instrument_token' => '3002',
            'symbol' => 'NIFTYIT26AUGFUT',
            'name' => 'NIFTYIT',
            'instrument_type' => 'FUTIDX',
            'expiry_date' => '2026-08-28',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_suggest_groups_acc_with_packages(): void
    {
        $hits = app(CatalogueSuggestQuery::class)->suggest('ACC');
        $this->assertNotEmpty($hits);
        $acc = collect($hits)->first(fn ($h) => $h->symbol === 'ACC');
        $this->assertNotNull($acc);
        $this->assertTrue($acc->hasCash);
        $this->assertTrue($acc->hasFutures);
        $this->assertTrue($acc->hasOptions);
        $this->assertFalse($acc->hasContinuous);
    }

    /** 23 Nov: SmartAPI lists FINNIFTY twice (26037 untyped, 99926037 AMXIDX); the index must map to the index row. */
    public function test_an_index_maps_to_smartapis_index_row_not_an_untyped_namesake(): void
    {
        foreach ([['26037', null], ['99926037', 'AMXIDX']] as [$token, $type]) {
            DB::table('instrument_master')->insert(['source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => $token,
                'symbol' => $type ? 'Nifty Fin Service' : 'FINNIFTY', 'name' => 'FINNIFTY', 'instrument_type' => $type,
                'expiry_date' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $user = User::factory()->create(['is_super_admin' => true]);

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray(['symbol' => 'FINNIFTY', 'display_name' => 'Fin Nifty',
            'market_type' => 'index', 'venue' => 'NSE', 'index' => true]), $user->id);

        $id = DB::table('instruments')->where('canonical_key', 'NSE:FINNIFTY:INDEX')->value('id');
        $this->assertSame('99926037', DB::table('provider_instrument_map')->where('provider', 'smartapi')->where('instrument_id', $id)->value('provider_token'));
        $this->assertNull(DB::table('provider_instrument_map')->where('provider', 'fyers')->where('instrument_id', $id)->value('provider_symbol'));
    }

    /** 6 Dec 2026: SmartAPI names India VIX 'INDIA VIX' (a space), Fyers 'INDIAVIX': both map onto NSE:INDIAVIX:INDEX. */
    public function test_india_vix_maps_to_smartapi_and_fyers_despite_the_space_in_smartapis_name(): void
    {
        DB::table('instrument_master')->insert([
            ['source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '99926017', 'symbol' => 'India VIX', 'name' => 'INDIA VIX',
                'instrument_type' => 'AMXIDX', 'expiry_date' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['source' => 'fyers', 'exchange' => 'NSE', 'instrument_token' => '101000000026017', 'symbol' => 'NSE:INDIAVIX-INDEX', 'name' => 'INDIAVIX',
                'instrument_type' => null, 'expiry_date' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $user = User::factory()->create(['is_super_admin' => true]);

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray(['symbol' => 'INDIAVIX', 'display_name' => 'India VIX',
            'market_type' => 'index', 'venue' => 'NSE', 'index' => true, 'spot_history_mode' => 'backfill', 'backfill_years' => 5]), $user->id);

        $id = DB::table('instruments')->where('canonical_key', 'NSE:INDIAVIX:INDEX')->value('id');
        $this->assertNotNull($id);
        $this->assertSame('99926017', DB::table('provider_instrument_map')->where('provider', 'smartapi')->where('instrument_id', $id)->value('provider_token'));
        $this->assertSame('NSE:INDIAVIX-INDEX', DB::table('provider_instrument_map')->where('provider', 'fyers')->where('instrument_id', $id)->value('provider_symbol'));
        $p = DB::table('collection_policies')->where('scope_type', 'product')->where('fact_type', 'bars')
            ->where('scope_id', DB::table('instruments')->where('id', $id)->value('product_id'))->first();
        $this->assertTrue((bool) $p->backfill_enabled);
        $this->assertSame(1825, (int) $p->history_depth_days);
    }

    /** 23 Nov: an index gets its Fyers symbol too, so a refused SmartAPI request has a fallback. */
    public function test_an_index_is_also_mapped_to_its_fyers_index_symbol(): void
    {
        DB::table('instrument_master')->insert(['source' => 'fyers', 'exchange' => 'NSE', 'instrument_token' => '101000000026009',
            'symbol' => 'NSE:NIFTYBANK-INDEX', 'name' => 'BANKNIFTY', 'instrument_type' => null, 'expiry_date' => null,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['is_super_admin' => true]);

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray(['symbol' => 'BANKNIFTY', 'display_name' => 'Bank Nifty',
            'market_type' => 'index', 'venue' => 'NSE', 'index' => true]), $user->id);

        $id = DB::table('instruments')->where('canonical_key', 'NSE:BANKNIFTY:INDEX')->value('id');
        $this->assertSame('NSE:NIFTYBANK-INDEX', DB::table('provider_instrument_map')->where('provider', 'fyers')->where('instrument_id', $id)->value('provider_symbol'));
    }

    public function test_onboard_acc_cash_creates_bars_policy_not_option_chain(): void
    {
        $user = User::factory()->create(['is_super_admin' => true]);
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'ACC',
            'display_name' => 'ACC',
            'market_type' => 'equity',
            'venue' => 'NSE',
            'cash' => true,
            'spot_history_mode' => 'backfill',
            'backfill_years' => 5,
        ]);

        $result = app(MarketOnboardService::class)->apply($req, $user->id);

        $this->assertContains('Cash', $result['packages_enabled']);
        $this->assertDatabaseHas('products', ['code' => 'ACC_CASH']);
        $this->assertDatabaseHas('collection_policies', [
            'fact_type' => 'bars',
            'is_active' => true,
            'backfill_enabled' => true,
        ]);
        $this->assertDatabaseMissing('collection_policies', ['fact_type' => 'option_chain']);
        $this->assertDatabaseHas('instruments', ['canonical_key' => 'NSE:ACC:EQ']);
        $this->assertDatabaseMissing('instruments', ['canonical_key' => 'NSE:ACC:CONT']);
    }

    public function test_onboard_crudeoil_continuous_no_cash(): void
    {
        $user = User::factory()->create();
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'CRUDEOIL',
            'display_name' => 'Crudeoil',
            'market_type' => 'commodity',
            'venue' => 'MCX',
            'continuous' => true,
            'futures_current_month' => true,
        ]);

        $result = app(MarketOnboardService::class)->apply($req, $user->id);

        // Asking for a continuous series no longer MINTS one. A continuous series is a derived
        // projection over dated contracts (migration 2026_07_29_110000) — creating it as an
        // instrument gave it the front contract's provider token, so the "series" silently changed
        // contract at every roll and stepped by the inter-contract spread.
        $this->assertDatabaseMissing('products', ['code' => 'CRUDEOIL_CONT']);
        $this->assertDatabaseMissing('instruments', ['canonical_key' => 'MCX:CRUDEOIL:CONT']);
        $this->assertDatabaseMissing('instruments', ['kind' => 'continuous_future']);
        $this->assertDatabaseMissing('instruments', ['canonical_key' => 'MCX:CRUDEOIL:FRONT']);

        // The dated contracts — the real identity — are still onboarded.
        $this->assertTrue(
            DB::table('instruments')->where('canonical_key', 'like', 'MCX:CRUDEOIL:FUT:%')->exists()
        );
    }

    public function test_onboard_options_forward_only_and_selector(): void
    {
        $user = User::factory()->create();
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'ACC',
            'display_name' => 'ACC',
            'market_type' => 'equity',
            'venue' => 'NSE',
            'options_current_month' => true,
            'options_roll_mode' => 'monthly',
            'strike_mode' => 'atm_band',
            'strike_count' => 10,
        ]);

        app(MarketOnboardService::class)->apply($req, $user->id);

        $policy = DB::table('collection_policies')->where('fact_type', 'option_chain')->first();
        $this->assertNotNull($policy);
        $this->assertFalse((bool) $policy->backfill_enabled);
        $this->assertTrue((bool) $policy->is_prospective_only);
        $selector = json_decode($policy->selector, true);
        $this->assertTrue($selector['current_month'] ?? false);
        $this->assertSame('atm_band', $selector['strike_mode'] ?? null);

        // Without a session the capture catalog silently skips the policy, and without `fut`
        // the ATM reference throws — either one means "shows ON, collects nothing".
        $capture = $selector['capture'];
        $this->assertNotEmpty($capture['session']);
        $this->assertSame(['nse_fo', 'FUTSTK'], $capture['fut']);
        $this->assertSame('nse_fo', $capture['opt']);
    }

    public function test_commodity_options_route_to_the_mcx_capture_session(): void
    {
        $user = User::factory()->create();
        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'CRUDEOIL',
            'display_name' => 'Crudeoil',
            'market_type' => 'commodity',
            'venue' => 'MCX',
            'options_current_month' => true,
        ]), $user->id);

        $selector = json_decode(
            DB::table('collection_policies')->where('fact_type', 'option_chain')->value('selector'),
            true,
        );

        $this->assertSame('mcx', $selector['capture']['session']);
        $this->assertSame(['mcx_fo', 'FUTCOM'], $selector['capture']['fut']);
    }

    public function test_each_expiry_keeps_its_own_strike_scope(): void
    {
        $user = User::factory()->create();
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'NIFTY',
            'display_name' => 'Nifty 50',
            'market_type' => 'index',
            'venue' => 'NSE',
            'options_current_month' => true,
            'options_roll_mode' => 'monthly',
            'option_expiries' => ['2026-08-25', '2026-09-29', '2026-10-27'],
            'option_expiry_scopes' => [
                ['slot' => 1, 'strike_mode' => 'full_chain'],
                ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 20],
                ['slot' => 3, 'strike_mode' => 'atm_band', 'atm_band' => 10],
            ],
        ]);

        app(MarketOnboardService::class)->apply($req, $user->id);

        $capture = json_decode(
            DB::table('collection_policies')->where('fact_type', 'option_chain')->value('selector'),
            true,
        )['capture'];

        $this->assertSame(3, $capture['expiry_count']);
        $this->assertSame('full_chain', $capture['expiry_scopes'][0]['strike_mode']);
        $this->assertSame(20, $capture['expiry_scopes'][1]['atm_band']);
        $this->assertSame(10, $capture['expiry_scopes'][2]['atm_band']);
        // Rolling scopes are ordinal so slot 1 keeps following the front contract.
        $this->assertSame([1, 2, 3], array_column($capture['expiry_scopes'], 'slot'));
        $this->assertNull($capture['expiry_scopes'][0]['date']);
    }

    public function test_unticking_rolling_pins_the_scopes_to_their_dates(): void
    {
        $user = User::factory()->create();
        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC',
            'display_name' => 'ACC',
            'market_type' => 'equity',
            'venue' => 'NSE',
            'options_current_month' => false,
            'option_expiries' => ['2026-08-25'],
            'option_expiry_scopes' => [['date' => '2026-08-25', 'strike_mode' => 'atm_band', 'atm_band' => 5]],
        ]), $user->id);

        $capture = json_decode(
            DB::table('collection_policies')->where('fact_type', 'option_chain')->value('selector'),
            true,
        )['capture'];

        $this->assertSame('fixed', $capture['expiry_mode']);
        $this->assertSame('2026-08-25', $capture['expiry_scopes'][0]['date']);
        $this->assertNull($capture['expiry_scopes'][0]['slot']);
    }

    public function test_a_single_full_chain_expiry_still_requires_budget_ack(): void
    {
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'NIFTY',
            'display_name' => 'Nifty 50',
            'market_type' => 'index',
            'venue' => 'NSE',
            'options_current_month' => true,
            'option_expiries' => ['2026-08-25', '2026-09-29'],
            'option_expiry_scopes' => [
                ['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 10],
                ['slot' => 2, 'strike_mode' => 'full_chain'],
            ],
        ]);

        $this->assertTrue(app(MarketOnboardService::class)->propose($req)['requires_budget_ack']);
    }

    public function test_the_estimate_grows_with_per_expiry_depth(): void
    {
        $base = [
            'symbol' => 'NIFTY', 'display_name' => 'Nifty 50', 'market_type' => 'index', 'venue' => 'NSE',
            'options_current_month' => true, 'option_expiries' => ['2026-08-25', '2026-09-29'],
        ];
        $service = app(MarketOnboardService::class);

        $narrow = $service->propose(MarketOnboardRequest::fromArray($base + ['option_expiry_scopes' => [
            ['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 5],
            ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 5],
        ]]));

        $wide = $service->propose(MarketOnboardRequest::fromArray($base + ['option_expiry_scopes' => [
            ['slot' => 1, 'strike_mode' => 'full_chain'],
            ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 20],
        ]]));

        $this->assertGreaterThan(
            $narrow['estimated_rows_per_day'],
            $wide['estimated_rows_per_day'],
            'A deeper board must project more rows/day.',
        );
    }

    public function test_current_selection_reads_back_what_is_collected(): void
    {
        $user = User::factory()->create();
        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'NIFTY', 'display_name' => 'Nifty 50', 'market_type' => 'index', 'venue' => 'NSE',
            'index' => true,
            'options_current_month' => true,
            'option_expiries' => ['2026-08-25', '2026-09-29'],
            'option_expiry_scopes' => [
                ['slot' => 1, 'strike_mode' => 'full_chain'],
                ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 20],
            ],
        ]), $user->id);

        $current = app(MarketOnboardService::class)->currentSelection('NIFTY', 'NSE');

        $this->assertTrue($current['index']);
        $this->assertFalse($current['cash']);
        $this->assertTrue($current['options_current_month']);
        $this->assertSame('full_chain', $current['option_expiry_scopes'][0]['strike_mode']);
        $this->assertSame(20, $current['option_expiry_scopes'][1]['atm_band']);
    }

    public function test_current_selection_is_null_when_nothing_is_collected(): void
    {
        $this->assertNull(app(MarketOnboardService::class)->currentSelection('NOTHING', 'NSE'));
    }

    /** Editing must be able to remove a package, not only add one. */
    public function test_editing_stops_an_unticked_package_without_deleting_it(): void
    {
        $user = User::factory()->create();
        $service = app(MarketOnboardService::class);

        $service->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC', 'display_name' => 'ACC', 'market_type' => 'equity', 'venue' => 'NSE',
            'cash' => true,
            'options_current_month' => true,
            'option_expiries' => ['2026-08-25'],
            'option_expiry_scopes' => [['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 10]],
        ]), $user->id);

        $optionPolicyId = DB::table('collection_policies')->where('fact_type', 'option_chain')->value('id');
        $this->assertNotNull($optionPolicyId);

        // Re-save with options unticked.
        $service->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC', 'display_name' => 'ACC', 'market_type' => 'equity', 'venue' => 'NSE',
            'cash' => true,
            'replace_existing' => true,
        ]), $user->id);

        $option = DB::table('collection_policies')->where('id', $optionPolicyId)->first();
        $this->assertFalse((bool) $option->is_active, 'Unticked package must stop collecting.');
        $this->assertNotNull($option, 'Stopping must never delete the policy row.');

        $this->assertNull(app(MarketOnboardService::class)->currentSelection('ACC', 'NSE')['options_current_month'] ?: null);
        $this->assertTrue(app(MarketOnboardService::class)->currentSelection('ACC', 'NSE')['cash']);
    }

    /** A plain onboard must never silently stop packages it simply didn't mention. */
    public function test_a_plain_onboard_does_not_stop_existing_packages(): void
    {
        $user = User::factory()->create();
        $service = app(MarketOnboardService::class);

        $service->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC', 'display_name' => 'ACC', 'market_type' => 'equity', 'venue' => 'NSE', 'cash' => true,
        ]), $user->id);

        $service->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC', 'display_name' => 'ACC', 'market_type' => 'equity', 'venue' => 'NSE',
            'options_current_month' => true,
        ]), $user->id);

        $this->assertTrue(app(MarketOnboardService::class)->currentSelection('ACC', 'NSE')['cash']);
    }

    public function test_editing_changes_the_strike_depth_of_an_existing_expiry(): void
    {
        $user = User::factory()->create();
        $service = app(MarketOnboardService::class);
        $base = [
            'symbol' => 'NIFTY', 'display_name' => 'Nifty 50', 'market_type' => 'index', 'venue' => 'NSE',
            'options_current_month' => true, 'option_expiries' => ['2026-08-25'],
        ];

        $service->apply(MarketOnboardRequest::fromArray($base + [
            'option_expiry_scopes' => [['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 10]],
        ]), $user->id);

        $service->apply(MarketOnboardRequest::fromArray($base + [
            'replace_existing' => true,
            'option_expiry_scopes' => [['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 35]],
        ]), $user->id);

        $capture = json_decode(
            DB::table('collection_policies')->where('fact_type', 'option_chain')->value('selector'),
            true,
        )['capture'];

        $this->assertSame(35, $capture['expiry_scopes'][0]['atm_band']);
        $this->assertSame(1, DB::table('collection_policies')->where('fact_type', 'option_chain')->count());
    }

    public function test_stop_keeps_policy_row_and_turns_off(): void
    {
        $user = User::factory()->create();
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'NIFTYIT',
            'display_name' => 'Niftyit',
            'market_type' => 'index',
            'venue' => 'NSE',
            'index' => true,
        ]);
        $result = app(MarketOnboardService::class)->apply($req, $user->id);
        $policyId = $result['policy_ids'][0];

        app(MarketOnboardService::class)->setPackageCollecting($policyId, false, $user->id);

        $policy = DB::table('collection_policies')->where('id', $policyId)->first();
        $this->assertFalse((bool) $policy->is_active);
        $this->assertDatabaseHas('instruments', ['canonical_key' => 'NSE:NIFTYIT:INDEX']);
    }

    /**
     * The wizard has no quotes control, so an edit must leave a quotes policy alone. It used to
     * treat every unlisted policy as deselected and stop it — and quotes is the only source of
     * open interest, which cannot be backfilled, so each save destroyed unrecoverable data.
     */
    public function test_editing_an_instrument_does_not_stop_the_quotes_policy_the_wizard_cannot_express(): void
    {
        $user = User::factory()->create();
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'NIFTYIT', 'display_name' => 'Niftyit',
            'market_type' => 'index', 'venue' => 'NSE', 'index' => true,
        ]);
        $service = app(MarketOnboardService::class);
        $result = $service->apply($req, $user->id);

        // A quotes policy on the same underlying + exchange, exactly as the futures seed creates.
        $product = DB::table('collection_policies')->where('id', $result['policy_ids'][0])->value('scope_id');
        $quotesId = DB::table('collection_policies')->insertGetId([
            'scope_type' => 'product', 'scope_id' => $product, 'fact_type' => 'quotes',
            'granularity' => null, 'cadence_seconds' => 60, 'provider_precedence' => json_encode(['smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'live_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Re-save the SAME selection — the edit path that was stopping quotes every time.
        $service->apply($req, $user->id);

        $quotes = DB::table('collection_policies')->where('id', $quotesId)->first();
        $this->assertTrue((bool) $quotes->is_active, 'quotes must survive an edit the wizard cannot express');
        $this->assertTrue((bool) $quotes->live_enabled);
    }

    /** F&O-only index still gets a durable TG identity for cross-table joins. */
    public function test_futures_only_index_onboard_creates_primary_identity(): void
    {
        $user = User::factory()->create();
        DB::table('instrument_master')->insert([
            'source' => 'smartapi',
            'exchange' => 'NFO',
            'instrument_token' => '3100',
            'symbol' => 'FINNIFTY26AUGFUT',
            'name' => 'FINNIFTY',
            'instrument_type' => 'FUTIDX',
            'expiry_date' => '2026-08-25',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'FINNIFTY',
            'display_name' => 'Nifty Fin Svc',
            'market_type' => 'index',
            'venue' => 'NSE',
            'futures_current_month' => true,
        ]), $user->id);

        $this->assertDatabaseHas('instruments', [
            'canonical_key' => 'NSE:FINNIFTY:INDEX',
            'kind' => 'index',
            'is_active' => true,
        ]);

        $parentId = (int) DB::table('instruments')->where('canonical_key', 'NSE:FINNIFTY:INDEX')->value('id');
        $this->assertTrue(
            DB::table('instruments')
                ->where('kind', 'future')
                ->where('canonical_key', 'like', 'NSE:FINNIFTY:FUT:%')
                ->where('settles_against_instrument_id', $parentId)
                ->exists(),
            'Dated futures must point at the family TG identity.',
        );
        $this->assertTrue(
            DB::table('provider_instrument_map as m')
                ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
                ->where('i.kind', 'future')
                ->where('i.canonical_key', 'like', 'NSE:FINNIFTY:FUT:%')
                ->where('m.parent_tg_id', $parentId)
                ->exists(),
            'provider_instrument_map must carry parent_tg_id for derived contracts.',
        );
    }

    /** Options-only equity still gets a durable equity TG identity. */
    public function test_options_only_equity_onboard_creates_primary_identity(): void
    {
        $user = User::factory()->create();

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'ACC',
            'display_name' => 'ACC',
            'market_type' => 'equity',
            'venue' => 'NSE',
            'options_current_month' => true,
            'option_expiries' => ['2026-08-28'],
            'option_expiry_scopes' => [['slot' => 1, 'strike_mode' => 'atm_band', 'atm_band' => 5]],
        ]), $user->id);

        $this->assertDatabaseHas('instruments', [
            'canonical_key' => 'NSE:ACC:EQ',
            'kind' => 'equity',
            'is_active' => true,
        ]);
    }

    /** Commodity dated futures parent to the continuous TG identity. */
    /**
     * A commodity future has NO parent series to settle against.
     *
     * It used to point at a `:CONT` row, which existed only to be that parent — a placeholder
     * standing in for "the canonical commodity price series" while holding no observed bars. MCX
     * carries no spot and no index, so the honest answer is that the dated contract IS the
     * identity and its parent is null.
     */
    public function test_commodity_futures_have_no_continuous_parent(): void
    {
        $user = User::factory()->create();

        app(MarketOnboardService::class)->apply(MarketOnboardRequest::fromArray([
            'symbol' => 'CRUDEOIL',
            'display_name' => 'Crudeoil',
            'market_type' => 'commodity',
            'venue' => 'MCX',
            'futures_current_month' => true,
            'future_expiries' => ['2026-08-19'],
        ]), $user->id);

        $this->assertDatabaseMissing('instruments', ['canonical_key' => 'MCX:CRUDEOIL:CONT']);
        $this->assertDatabaseHas('instruments', [
            'canonical_key' => 'MCX:CRUDEOIL:FUT:20260819',
            'settles_against_instrument_id' => null,
        ]);
    }

    public function test_propose_full_chain_requires_budget_ack(): void
    {
        $req = MarketOnboardRequest::fromArray([
            'symbol' => 'ACC',
            'display_name' => 'ACC',
            'market_type' => 'equity',
            'venue' => 'NSE',
            'options_current_month' => true,
            'strike_mode' => 'full_chain',
        ]);
        $proposal = app(MarketOnboardService::class)->propose($req);
        $this->assertTrue($proposal['requires_budget_ack']);
    }
}
