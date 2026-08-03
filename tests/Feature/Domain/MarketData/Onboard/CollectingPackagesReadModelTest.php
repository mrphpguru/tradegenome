<?php

namespace Tests\Feature\Domain\MarketData\Onboard;

use App\Domain\MarketData\Onboard\CollectingPackagesReadModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollectingPackagesReadModelTest extends TestCase
{
    use RefreshDatabase;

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
