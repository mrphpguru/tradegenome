<?php

namespace Tests\Feature\Domain\MarketData\Onboard;

use App\Domain\MarketData\Onboard\CollectingPackagesReadModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollectingPackagesReadModelTest extends TestCase
{
    use RefreshDatabase;

    private int $cashProduct;

    private int $futProduct;

    private function seedProviders(): void
    {
        config()->set('marketdata.provider_roster', [
            ['provider' => 'smartapi', 'label' => 'SmartAPI', 'lane' => 'collection'],
            ['provider' => 'fyers', 'label' => 'Fyers', 'lane' => 'collection'],
            ['provider' => 'twelvedata', 'label' => 'TwelveData', 'lane' => 'forex'],
        ]);

        DB::table('provider_capabilities')->insert([
            'provider' => 'smartapi', 'venue_code' => '*', 'fact_type' => 'bars',
            'is_supported' => true, 'is_verified' => true, 'notes' => null,
            'max_history_days' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $cash = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->cashProduct, 'exchange_segment_id' => 1,
            'kind' => 'equity', 'symbol' => 'ACC-EQ', 'canonical_key' => 'NSE:ACC:CASH',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $aug = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->futProduct, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'ACC26AUGFUT', 'canonical_key' => 'NSE:ACC:FUT:2026-08-28',
            'expiry_date' => '2026-08-28', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sep = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $this->futProduct, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'ACC26SEPFUT', 'canonical_key' => 'NSE:ACC:FUT:2026-09-25',
            'expiry_date' => '2026-09-25', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('provider_instrument_map')->insert([
            ['instrument_id' => $cash, 'provider' => 'smartapi', 'provider_token' => '2885', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['instrument_id' => $aug, 'provider' => 'smartapi', 'provider_token' => '5501', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['instrument_id' => $sep, 'provider' => 'smartapi', 'provider_token' => '5502', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /** An instrument is one row however many packages it collects. */
    public function test_packages_of_one_instrument_collapse_into_a_single_row(): void
    {
        $this->seedPolicies();

        $rows = app(CollectingPackagesReadModel::class)->rows();

        $this->assertSame(['ACC', 'Nifty 50'], array_column($rows, 'name'));

        $acc = $rows[0];
        $this->assertCount(2, $acc['packages'], 'ACC collects cash + futures.');
        $this->assertEqualsCanonicalizing(
            ['Cash', 'Futures'],
            array_column($acc['packages'], 'package'),
        );
    }

    public function test_status_reports_partly_on_when_some_packages_are_stopped(): void
    {
        $this->seedPolicies();

        $rows = collect(app(CollectingPackagesReadModel::class)->rows())->keyBy('name');

        $this->assertSame('Partly on', $rows['ACC']['status']);
        $this->assertSame(1, $rows['ACC']['on_count']);
        $this->assertSame(2, $rows['ACC']['total']);
        $this->assertTrue($rows['ACC']['on']);

        $this->assertSame('OFF', $rows['Nifty 50']['status']);
        $this->assertFalse($rows['Nifty 50']['on']);
    }

    /** Every roster provider is named on every row — silence about a provider is not an answer. */
    public function test_each_row_names_every_provider_with_its_broker_token(): void
    {
        $this->seedPolicies();
        $this->seedProviders();

        $providers = collect(app(CollectingPackagesReadModel::class)->rows())
            ->firstWhere('name', 'ACC')['providers'];

        $byProvider = collect($providers)->keyBy('provider');

        $this->assertSame('2885', $byProvider['smartapi']['token']);
        $this->assertSame(['bars'], $byProvider['smartapi']['facts']);
        $this->assertSame('unmapped', $byProvider['fyers']['role']);
        $this->assertSame('other lane', $byProvider['twelvedata']['role']);
    }

    /** Cash and futures packages carry the owning provider's broker ids; options stay blank for now. */
    public function test_each_package_reports_which_provider_collects_it(): void
    {
        $this->seedPolicies();
        $this->seedProviders();

        $packages = collect(app(CollectingPackagesReadModel::class)->rows())
            ->firstWhere('name', 'ACC')['packages'];

        $byPackage = collect($packages)->keyBy('package');

        $this->assertSame('SmartAPI', $byPackage['Cash']['collected_by']);
        $this->assertSame(
            [['token' => '2885', 'label' => null]],
            $byPackage['Cash']['provider_ids'],
        );
        $this->assertNotEmpty($byPackage['Cash']['instrument_ids']);
        $this->assertSame('equity', $byPackage['Cash']['instrument_ids'][0]['kind']);

        $acc = collect(app(CollectingPackagesReadModel::class)->rows())->firstWhere('name', 'ACC');
        $this->assertSame($byPackage['Cash']['instrument_ids'][0]['id'], $acc['tg_id']);

        $this->assertSame('SmartAPI', $byPackage['Futures']['collected_by']);
        $this->assertSame(
            [
                ['token' => '5501', 'label' => 'Aug 2026'],
                ['token' => '5502', 'label' => 'Sep 2026'],
            ],
            $byPackage['Futures']['provider_ids'],
        );
        $this->assertCount(2, $byPackage['Futures']['instrument_ids']);
    }

    /** An index can collect only futures while its spot instrument has no product_id — TG ID must still resolve. */
    public function test_an_index_row_uses_the_underlying_spot_instrument_as_tg_id(): void
    {
        $this->seedPolicies();

        $niftyUnderlying = (int) DB::table('underlyings')->where('symbol', 'NIFTY')->value('id');
        $spotId = DB::table('instruments')->insertGetId([
            'underlying_id' => $niftyUnderlying,
            'product_id' => null,
            'exchange_segment_id' => 1,
            'kind' => 'index',
            'symbol' => 'NIFTY',
            'canonical_key' => 'NSE_IDX|NIFTY|spot',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Turn the Nifty options policy into an on row so Nifty appears as collecting.
        DB::table('collection_policies')
            ->where('scope_type', 'product')
            ->where('fact_type', 'option_chain')
            ->update(['is_active' => true, 'live_enabled' => true]);

        $nifty = collect(app(CollectingPackagesReadModel::class)->rows())->firstWhere('name', 'Nifty 50');

        $this->assertNotNull($nifty);
        $this->assertSame($spotId, $nifty['tg_id']);
    }

    public function test_commodity_row_uses_continuous_identity_as_tg_id(): void
    {
        $this->seedPolicies();

        $mcx = (int) DB::table('exchanges')->where('code', 'MCX')->value('id');
        $seg = (int) DB::table('exchange_segments')->value('id');

        $crudeUnderlying = (int) DB::table('underlyings')->insertGetId([
            'symbol' => 'CRUDEOIL', 'name' => 'Crude Oil', 'asset_class' => 'commodity',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $contId = DB::table('instruments')->insertGetId([
            'underlying_id' => $crudeUnderlying,
            'product_id' => null,
            'exchange_segment_id' => $seg,
            'kind' => 'continuous_future',
            'symbol' => 'CRUDEOIL!1',
            'canonical_key' => 'MCX:CRUDEOIL:CONT',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $futProduct = DB::table('products')->insertGetId([
            'exchange_id' => $mcx,
            'exchange_segment_id' => $seg,
            'underlying_id' => $crudeUnderlying,
            'code' => 'CRUDEOIL_FUT',
            'name' => 'Crude Oil Futures',
            'kind' => 'future',
            'quote_currency' => 'INR',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('collection_policies')->insert([
            'scope_type' => 'product',
            'scope_id' => $futProduct,
            'fact_type' => 'bars',
            'provider_precedence' => json_encode(['smartapi']),
            'is_active' => true,
            'live_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = collect(app(CollectingPackagesReadModel::class)->rows())->firstWhere('symbol', 'CRUDEOIL');

        $this->assertNotNull($row);
        $this->assertSame($contId, $row['tg_id']);
    }

    public function test_a_broker_token_is_searchable(): void
    {
        $this->seedPolicies();
        $this->seedProviders();

        $this->assertSame(
            ['ACC'],
            array_column(app(CollectingPackagesReadModel::class)->rows('2885'), 'name'),
        );
    }

    public function test_search_matches_name_package_and_venue(): void
    {
        $this->seedPolicies();

        $model = app(CollectingPackagesReadModel::class);

        $this->assertCount(2, $model->rows());
        $this->assertSame(['ACC'], array_column($model->rows('acc'), 'name'));
        $this->assertSame(['Nifty 50'], array_column($model->rows('option'), 'name'));
        $this->assertSame(['ACC'], array_column($model->rows('nse'), 'name'));
        $this->assertSame([], $model->rows('zzzz'));
    }

    public function test_sort_by_name_status_and_package_count(): void
    {
        $this->seedPolicies();

        $model = app(CollectingPackagesReadModel::class);

        $this->assertSame(['ACC', 'Nifty 50'], array_column($model->rows('', 'name', 'asc'), 'name'));
        $this->assertSame(['Nifty 50', 'ACC'], array_column($model->rows('', 'name', 'desc'), 'name'));

        $this->assertSame(['OFF', 'Partly on'], array_column($model->rows('', 'status', 'asc'), 'status'));

        // Nifty has one package, ACC two.
        $this->assertSame(['Nifty 50', 'ACC'], array_column($model->rows('', 'packages', 'asc'), 'name'));
    }

    public function test_unknown_sort_column_falls_back_to_name(): void
    {
        $this->seedPolicies();

        $names = array_column(app(CollectingPackagesReadModel::class)->rows('', 'drop table', 'asc'), 'name');
        $this->assertSame(['ACC', 'Nifty 50'], $names);
    }

    /** A rolling option plan shows the dates captured now, not the dates of the day it was saved (8 Dec 2026). */
    public function test_rolling_option_plan_shows_live_dates_not_stale_saved_ones(): void
    {
        $this->seedPolicies();
        DB::table('collection_policies')->where('fact_type', 'option_chain')->update(['selector' => json_encode([
            'expiries' => ['2020-08-11'],
            'capture' => ['name' => 'NIFTY', 'opt' => 'NFO', 'current_month' => true, 'expiry_mode' => 'next',
                'expiries' => ['2020-08-11'], 'strike_mode' => 'atm_band', 'atm_band' => 10],
        ])]);
        $nifty = collect(app(CollectingPackagesReadModel::class)->rows())->firstWhere('symbol', 'NIFTY');
        $label = collect($nifty['packages'])->firstWhere('fact', 'Option chain (not candles)')['package'];

        $this->assertStringContainsString('Current month (next)', $label);
        $this->assertStringNotContainsString('2020', $label);
    }

    /** A saved fixed date that has passed is no longer collected, so it is not listed. */
    public function test_expired_fixed_dates_are_not_listed(): void
    {
        $this->seedPolicies();
        DB::table('collection_policies')->where('fact_type', 'option_chain')->update(['selector' => json_encode([
            'capture' => ['name' => 'NIFTY', 'expiry_mode' => 'fixed', 'expiries' => ['2020-08-11', '2099-01-06'],
                'strike_mode' => 'atm_band', 'atm_band' => 10],
        ])]);

        $nifty = collect(app(CollectingPackagesReadModel::class)->rows())->firstWhere('symbol', 'NIFTY');
        $label = collect($nifty['packages'])->firstWhere('fact', 'Option chain (not candles)')['package'];

        $this->assertStringContainsString('06 Jan 2099', $label);
        $this->assertStringNotContainsString('2020', $label);
    }

    private function seedPolicies(): void
    {
        $nse = DB::table('exchanges')->insertGetId([
            'code' => 'NSE', 'name' => 'NSE', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mcx = DB::table('exchanges')->insertGetId([
            'code' => 'MCX', 'name' => 'MCX', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR',
            'market_group' => 'india', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $seg = DB::table('exchange_segments')->insertGetId([
            'exchange_id' => $nse, 'code' => 'NSE_CM', 'name' => 'CM', 'kind' => 'cash',
            'session_open' => '09:15', 'session_close' => '15:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $acc = DB::table('underlyings')->insertGetId([
            'symbol' => 'ACC', 'name' => 'ACC', 'asset_class' => 'equity',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $nifty = DB::table('underlyings')->insertGetId([
            'symbol' => 'NIFTY', 'name' => 'Nifty 50', 'asset_class' => 'index',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $cash = DB::table('products')->insertGetId([
            'exchange_id' => $nse, 'underlying_id' => $acc, 'exchange_segment_id' => $seg,
            'code' => 'ACC_CASH', 'name' => 'ACC Cash', 'kind' => 'cash',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Same instrument, second package — must fold into the ACC row, not add another.
        $fut = DB::table('products')->insertGetId([
            'exchange_id' => $nse, 'underlying_id' => $acc, 'exchange_segment_id' => $seg,
            'code' => 'ACC_FUT', 'name' => 'ACC Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $opt = DB::table('products')->insertGetId([
            'exchange_id' => $mcx, 'underlying_id' => $nifty, 'exchange_segment_id' => $seg,
            'code' => 'NIFTY_OPT', 'name' => 'Nifty Options', 'kind' => 'option',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->cashProduct = $cash;
        $this->futProduct = $fut;

        $this->policy($cash, 'bars', true, null);
        $this->policy($fut, 'bars', false, json_encode(['futures_contracts' => ['current_month_role' => false, 'expiries' => []]]));
        $this->policy($opt, 'option_chain', false, json_encode([
            'current_month' => true,
            'strike_mode' => 'atm_band',
            'atm_band' => 10,
            'capture' => ['current_month' => true, 'strike_mode' => 'atm_band', 'atm_band' => 10],
        ]));
    }

    private function policy(int $productId, string $fact, bool $on, ?string $selector): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'product',
            'scope_id' => $productId,
            'fact_type' => $fact,
            'granularity' => $fact === 'bars' ? '1m' : null,
            'cadence_seconds' => 60,
            'provider_precedence' => json_encode(['smartapi']),
            'selector' => $selector,
            'is_active' => $on,
            'live_enabled' => $on,
            'backfill_enabled' => false,
            'is_prospective_only' => $fact === 'option_chain',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
