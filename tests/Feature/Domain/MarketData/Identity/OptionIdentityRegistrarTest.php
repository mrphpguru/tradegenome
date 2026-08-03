<?php

namespace Tests\Feature\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Product;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\CanonicalKeyBuilder;
use App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OptionIdentityRegistrarTest extends TestCase
{
    use RefreshDatabase;

    public function test_registers_ce_and_pe_from_history_not_from_master_alone(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', '2026-08-04', [24000, 24100]);
        // DABUR exists only in provider catalogue — must not become identity.
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => 'D1',
            'symbol' => 'DABUR26SEP470PE', 'name' => 'DABUR', 'instrument_type' => 'OPTSTK',
            'option_type' => 'PE', 'strike_price' => 470, 'expiry_date' => '2026-09-29',
            'is_active' => true,
        ]);
        $this->seedMasterOption('smartapi', 'NFO', 'NIFTY', '2026-08-04', 24000, 'CE', 'T24000CE');
        $this->seedMasterOption('smartapi', 'NFO', 'NIFTY', '2026-08-04', 24000, 'PE', 'T24000PE');

        $beforePolicies = DB::table('collection_policies')->count();
        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(2, $counts['contracts']);
        $this->assertSame(4, $counts['instruments']); // 2 strikes × CE/PE
        $this->assertSame(0, Instrument::where('canonical_key', 'like', '%DABUR%')->count());
        $this->assertSame(0, Underlying::where('symbol', 'DABUR')->count());
        $this->assertSame($beforePolicies, DB::table('collection_policies')->count());

        $keys = app(CanonicalKeyBuilder::class);
        $this->assertNotNull(Instrument::firstWhere('canonical_key', $keys->option('NSE', 'NIFTY', '2026-08-04', 24000, 'CE')));
        $this->assertNotNull(Instrument::firstWhere('canonical_key', $keys->option('NSE', 'NIFTY', '2026-08-04', 24000, 'PE')));
        $this->assertSame(1, Product::where('code', 'NIFTY_OPT')->count());
        $this->assertGreaterThanOrEqual(2, $counts['mappings']);
    }

    public function test_idempotent_and_preserves_numeric_ids(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', '2026-08-04', [24000]);
        $this->seedMasterOption('kotak', 'nse_fo', 'NIFTY', '2026-08-04', 24000, 'CE', 'K1');
        $this->seedMasterOption('kotak', 'nse_fo', 'NIFTY', '2026-08-04', 24000, 'PE', 'K2');

        $registrar = app(OptionIdentityRegistrar::class);
        $registrar->register(dryRun: false);
        $ids = Instrument::query()->where('kind', 'option')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $ids);

        $second = $registrar->register(dryRun: false);
        $this->assertSame(0, $second['instruments']);
        $this->assertSame($ids, Instrument::query()->where('kind', 'option')->orderBy('id')->pluck('id')->all());
        $this->assertSame(2, Instrument::where('kind', 'option')->count());
    }

    public function test_ambiguous_provider_token_is_withheld(): void
    {
        $this->seedCapture('TCS', 'nse_fo', '2026-08-25', [3000]);
        $this->seedMasterOption('smartapi', 'NFO', 'TCS', '2026-08-25', 3000, 'CE', 'A1');
        $this->seedMasterOption('smartapi', 'NFO', 'TCS', '2026-08-25', 3000, 'CE', 'A2'); // duplicate identity key, different token
        $this->seedMasterOption('smartapi', 'NFO', 'TCS', '2026-08-25', 3000, 'PE', 'P1');

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(2, $counts['instruments']);
        $this->assertGreaterThanOrEqual(1, $counts['ambiguous']);
        $ce = Instrument::where('option_type', 'CE')->first();
        $this->assertSame(0, DB::table('provider_instrument_map')->where('instrument_id', $ce->id)->where('provider', 'smartapi')->count());
    }

    public function test_dry_run_rolls_back(): void
    {
        $this->seedCapture('GOLD', 'mcx_fo', '2026-08-05', [150000]);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: true);

        $this->assertSame(1, $counts['contracts']);
        $this->assertSame(2, $counts['instruments']);
        $this->assertSame(0, Instrument::count());
        $this->assertSame(0, Product::where('kind', 'option')->count());
    }

    /** @param  list<int|float>  $strikes */
    private function seedCapture(string $underlying, string $exchange, string $expiry, array $strikes): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => $underlying,
            'exchange' => $exchange,
            'expiry_date' => $expiry,
            'captured_at' => now(),
            'future_ref' => 100,
            'future_oi' => 0,
            'atm_strike' => $strikes[0],
            'leg_count' => count($strikes) * 2,
            'status' => 'ok',
            'source' => 'kotak',
        ]);

        foreach ($strikes as $strike) {
            DB::table('option_chain_strikes')->insert([
                'capture_id' => $capture->id,
                'strike' => $strike,
                'ce_oi' => 1,
                'pe_oi' => 1,
                'ce_ltp' => 1,
                'pe_ltp' => 1,
                'ce_volume' => 0,
                'pe_volume' => 0,
            ]);
        }
    }

    private function seedMasterOption(
        string $source,
        string $exchange,
        string $name,
        string $expiry,
        float|int $strike,
        string $side,
        string $token,
    ): void {
        InstrumentMaster::create([
            'source' => $source,
            'exchange' => $exchange,
            'instrument_token' => $token,
            'symbol' => $name.$expiry.$strike.$side,
            'name' => $name,
            'instrument_type' => 'OPTIDX',
            'option_type' => $side,
            'strike_price' => $strike,
            'expiry_date' => $expiry,
            'lot_size' => 65,
            'is_active' => true,
        ]);
    }
}
