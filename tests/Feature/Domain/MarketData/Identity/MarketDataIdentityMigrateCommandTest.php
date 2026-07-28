<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\Dataset\Models\MarketCandle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * This command has never run on prod (identity plane is 0 rows — audit F3) and had no test
 * coverage before this. Covers the market_group addition (D11) and the basic bootstrap shape —
 * not exhaustive of every step (provider mapping, calendar, watch_set), just enough to catch a
 * crash or an obviously wrong write before this runs for real anywhere.
 */
class MarketDataIdentityMigrateCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_exchanges_with_market_group(): void
    {
        $this->artisan('market:identity-migrate')->assertSuccessful();

        $nse = Exchange::where('code', 'NSE')->first();
        $mcx = Exchange::where('code', 'MCX')->first();

        $this->assertNotNull($nse);
        $this->assertSame(Exchange::MARKET_GROUP_INDIAN, $nse->market_group);
        $this->assertNotNull($mcx);
        $this->assertSame(Exchange::MARKET_GROUP_INDIAN, $mcx->market_group);
    }

    public function test_seeds_instruments_and_backfills_candle_instrument_id(): void
    {
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => now(),
            'open' => 100, 'high' => 100, 'low' => 100, 'close' => 100,
        ]);

        $this->artisan('market:identity-migrate')->assertSuccessful();

        $instrument = Instrument::query()->whereHas('underlying', fn ($q) => $q->where('symbol', 'NIFTY'))->first();
        $this->assertNotNull($instrument);
        $this->assertSame($instrument->id, MarketCandle::where('instrument', 'NIFTY')->value('instrument_id'));
    }

    public function test_is_idempotent(): void
    {
        $this->artisan('market:identity-migrate')->assertSuccessful();
        $firstCount = Exchange::count();

        $this->artisan('market:identity-migrate')->assertSuccessful();

        $this->assertSame($firstCount, Exchange::count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('market:identity-migrate', ['--dry' => true])->assertSuccessful();

        $this->assertSame(0, Exchange::count());
    }

    public function test_maps_provider_instrument_when_master_row_exists(): void
    {
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '99926000',
            'symbol' => 'Nifty 50', 'name' => 'NIFTY', 'instrument_type' => 'AMXIDX',
        ]);

        $this->artisan('market:identity-migrate')->assertSuccessful();

        $this->assertDatabaseHas('provider_instrument_map', ['provider_token' => '99926000']);
    }
}
