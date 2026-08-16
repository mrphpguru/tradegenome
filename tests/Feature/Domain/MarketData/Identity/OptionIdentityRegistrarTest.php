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

    /** Fixture expiry, in the future relative to the capture — a capture of an expired contract. */
    private const EXPIRY = '2026-09-29';

    public function test_registers_ce_and_pe_from_history_not_from_master_alone(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', self::EXPIRY, [24000, 24100]);
        // DABUR exists only in provider catalogue — must not become identity.
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => 'D1',
            'symbol' => 'DABUR26SEP470PE', 'name' => 'DABUR', 'instrument_type' => 'OPTSTK',
            'option_type' => 'PE', 'strike_price' => 470, 'expiry_date' => '2026-09-29',
            'is_active' => true,
        ]);
        $this->seedMasterOption('smartapi', 'NFO', 'NIFTY', self::EXPIRY, 24000, 'CE', 'T24000CE');
        $this->seedMasterOption('smartapi', 'NFO', 'NIFTY', self::EXPIRY, 24000, 'PE', 'T24000PE');

        $beforePolicies = DB::table('collection_policies')->count();
        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(2, $counts['contracts']);
        $this->assertSame(4, $counts['instruments']); // 2 strikes × CE/PE
        $this->assertSame(0, Instrument::where('canonical_key', 'like', '%DABUR%')->count());
        $this->assertSame(0, Underlying::where('symbol', 'DABUR')->count());
        $this->assertSame($beforePolicies, DB::table('collection_policies')->count());

        $keys = app(CanonicalKeyBuilder::class);
        $this->assertNotNull(Instrument::firstWhere('canonical_key', $keys->option('NSE', 'NIFTY', self::EXPIRY, 24000, 'CE')));
        $this->assertNotNull(Instrument::firstWhere('canonical_key', $keys->option('NSE', 'NIFTY', self::EXPIRY, 24000, 'PE')));
        $this->assertSame(1, Product::where('code', 'NIFTY_OPT')->count());
        $this->assertGreaterThanOrEqual(2, $counts['mappings']);
    }

    /**
     * EVERY observed strike earns an identity — wings included.
     *
     * Identity records what the market listed and we saw. An ATM window here would mean a condor,
     * a ratio spread or a far OTM hedge could not be researched tomorrow on contracts the platform
     * demonstrably captured today.
     */
    public function test_every_observed_strike_gets_an_identity_however_far_from_the_money(): void
    {
        $strikes = range(23000, 25000, 50);   // 41 strikes, money at 24000
        $this->seedCapture('NIFTY', 'nse_fo', self::EXPIRY, $strikes, atm: 24000);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(41, $counts['contracts'], 'no distance-from-money filter');
        $this->assertSame(82, $counts['instruments'], '41 strikes × CE/PE');
        $this->assertSame(1, Instrument::where('strike', 23000)->where('option_type', 'PE')->count(), 'deep wing');
        $this->assertSame(1, Instrument::where('strike', 25000)->where('option_type', 'CE')->count(), 'other wing');
    }

    /** No expiry ranking either — a far-dated expiry we observed is as real as the front one. */
    public function test_every_observed_expiry_gets_an_identity_not_just_the_front_ones(): void
    {
        foreach ([10, 40, 100, 200, 300] as $days) {
            $this->seedCapture('NIFTY', 'nse_fo', now()->addDays($days)->toDateString(), [24000], atm: 24000);
        }

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(5, $counts['contracts'], 'all five expiries, not the front four');
        $this->assertSame(2, Instrument::whereDate('expiry_date', now()->addDays(300)->toDateString())->count());
    }

    /** Identity does not need the money to be located — ATM is a research concept, not an identity one. */
    public function test_a_capture_without_an_atm_reference_still_registers(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', self::EXPIRY, [24000, 24050], atm: null);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(2, $counts['contracts']);
        $this->assertSame(4, Instrument::where('kind', 'option')->count());
    }

    /** A corrupt strike is rejected and logged — never repaired into something plausible. */
    public function test_a_corrupt_strike_is_rejected_not_repaired(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', self::EXPIRY, [24000], atm: 24000);

        $capture = OptionChainCapture::query()->latest('id')->first();
        DB::table('option_chain_strikes')->insert([
            'capture_id' => $capture->id, 'strike' => 0,
            'ce_oi' => 0, 'pe_oi' => 0, 'ce_volume' => 0, 'pe_volume' => 0,
        ]);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(1, $counts['invalid_strike']);
        $this->assertSame(2, $counts['instruments'], 'only the valid strike became CE+PE');
        $this->assertSame(0, Instrument::where('strike', 0)->count());
    }

    /**
     * A mis-stamped expiry must not become a permanent instrument.
     *
     * Real defect, still in production history: CRUDEOIL and NATURALGAS carry captures stamped
     * 2036, observed only across five days in June 2026 and stopping the day their 2026
     * counterparts expired. Registering them would mint ~400 instruments for contracts that never
     * existed, and nothing downstream could tell them from real ones.
     */
    public function test_an_expiry_beyond_the_horizon_is_refused(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', now()->addDays(30)->toDateString(), [24000]);
        $this->seedCapture('CRUDEOIL', 'mcx_fo', now()->addYears(10)->toDateString(), [7600, 7700]);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(2, $counts['beyond_horizon'], 'both far-dated strikes refused');
        $this->assertSame(2, $counts['instruments'], 'only the near NIFTY strike became CE+PE');
        $this->assertSame(0, Instrument::where('canonical_key', 'like', '%CRUDEOIL%')->count());
    }

    /** The horizon is configurable, so a genuinely long-dated series can be admitted. */
    public function test_the_horizon_is_configurable(): void
    {
        config(['marketdata.options.identity_horizon_days' => 5000]);

        $this->seedCapture('CRUDEOIL', 'mcx_fo', now()->addYears(10)->toDateString(), [7600]);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: false);

        $this->assertSame(0, $counts['beyond_horizon']);
        $this->assertSame(2, $counts['instruments']);
    }

    public function test_idempotent_and_preserves_numeric_ids(): void
    {
        $this->seedCapture('NIFTY', 'nse_fo', self::EXPIRY, [24000]);
        $this->seedMasterOption('kotak', 'nse_fo', 'NIFTY', self::EXPIRY, 24000, 'CE', 'K1');
        $this->seedMasterOption('kotak', 'nse_fo', 'NIFTY', self::EXPIRY, 24000, 'PE', 'K2');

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
        $this->seedCapture('GOLD', 'mcx_fo', self::EXPIRY, [150000]);

        $counts = app(OptionIdentityRegistrar::class)->register(dryRun: true);

        $this->assertSame(1, $counts['contracts']);
        $this->assertSame(2, $counts['instruments']);
        $this->assertSame(0, Instrument::count());
        $this->assertSame(0, Product::where('kind', 'option')->count());
    }

    private static int $captureSeq = 0;

    /** @param float|int|null $atm defaults to the first strike; identity no longer depends on it */
    private function seedCapture(string $underlying, string $exchange, string $expiry, array $strikes, float|int|null $atm = 0): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => $underlying,
            'exchange' => $exchange,
            'expiry_date' => $expiry,
            // A DAY apart, because enumeration reads one capture per series per day — the money
            // barely moves within a session, so a day is the unit at which re-reading a board
            // tells you something new.
            'captured_at' => now()->addDays(self::$captureSeq++),
            'future_ref' => 100,
            'future_oi' => 0,
            'atm_strike' => $atm === 0 ? $strikes[0] : $atm,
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
