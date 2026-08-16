<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Providers\FyersCandleAcquisition;
use App\Domain\MarketData\Acquisition\Providers\SmartApiCandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\BarWriter;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use App\Domain\MarketData\Identity\Models\Instrument;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Step 1 certification — the canonical bars path is provider-neutral.
 *
 * The point of these tests is NOT that SmartAPI works or that Fyers works. It is that two sources
 * which agree on nothing provider-side — identifier kind, window format, timezone handling, auth
 * model, response shape — produce the SAME canonical bar and reach storage through the same writer.
 *
 * A third, deliberately non-broker source (a global vendor keyed by `exchange:symbol`, quoting in
 * epoch-UTC, authenticated by API key) is included to prove the port assumes no broker, no Indian
 * venue, no numeric token, no IST and no F&O.
 */
class ProviderNeutralBarAcquisitionTest extends TestCase
{
    use RefreshDatabase;

    private int $productId;

    /** @var array<string, int> canonical_key => instrument id */
    private array $instruments = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);
        config(['fyers.sidecar_url' => 'https://fyers-sidecar.test', 'fyers.sidecar_secret' => 's3cret']);

        $this->productId = DB::table('products')->insertGetId([
            'exchange_id' => 1, 'underlying_id' => 1, 'exchange_segment_id' => 1,
            'code' => 'X_FUT', 'name' => 'X Futures', 'kind' => 'future',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // The four representative instruments the certification brief names, spanning three venues.
        foreach ([
            'NSE:NIFTY:FUT:20260825' => ['NIFTY26AUGFUT', '58072', 'NFO', 'NSE:NIFTY26AUGFUT'],
            'NSE:BANKNIFTY:FUT:20260825' => ['BANKNIFTY26AUGFUT', '58067', 'NFO', 'NSE:BANKNIFTY26AUGFUT'],
            'MCX:CRUDEOIL:FUT:20260819' => ['CRUDEOIL26AUGFUT', '560977', 'MCX', 'MCX:CRUDEOIL26AUGFUT'],
            'BSE:SENSEX:FUT:20260825' => ['SENSEX26AUGFUT', '825622', 'BFO', 'BSE:SENSEX26AUGFUT'],
        ] as $canonicalKey => [$symbol, $token, $segment, $fyersSymbol]) {
            $id = DB::table('instruments')->insertGetId([
                'underlying_id' => 1, 'product_id' => $this->productId, 'exchange_segment_id' => 1,
                'kind' => 'future', 'symbol' => $symbol, 'canonical_key' => $canonicalKey,
                'expiry_date' => '2026-08-25', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->instruments[$canonicalKey] = $id;

            DB::table('instrument_capabilities')->insert([['instrument_id' => $id, 'capability' => 'bars']]);

            // The SAME canonical instrument, identified two completely different ways.
            DB::table('provider_instrument_map')->insert([
                ['instrument_id' => $id, 'provider' => 'smartapi', 'provider_token' => $token,
                    'provider_symbol' => $symbol, 'provider_segment' => $segment, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now()],
                ['instrument_id' => $id, 'provider' => 'fyers', 'provider_token' => null,
                    'provider_symbol' => $fyersSymbol, 'provider_segment' => $segment, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now()],
            ]);
        }
    }

    /** Every registered source answers the same three questions. */
    public function test_the_registry_exposes_sources_behind_one_port(): void
    {
        $registry = app(CandleAcquisitionRegistry::class);

        $this->assertContains('smartapi', $registry->providers());
        $this->assertContains('fyers', $registry->providers());

        foreach (['smartapi', 'fyers'] as $provider) {
            $this->assertInstanceOf(CandleAcquisition::class, $registry->for($provider));
        }
    }

    /** SmartAPI: numeric token + segment, response in exchange-local ISO with a +05:30 offset. */
    public function test_smartapi_produces_canonical_utc_bars_for_every_representative_instrument(): void
    {
        $this->fakeSmartApi([['2026-08-06T09:15:00+05:30', 100.0, 101.0, 99.0, 100.5, 250]]);

        foreach ($this->instruments as $key => $id) {
            $bars = app(SmartApiCandleAcquisition::class)->fetch(
                Instrument::find($id), Granularity::M1, $this->window()
            );

            $this->assertCount(1, $bars, "smartapi returned nothing for {$key}");
            $this->assertSame('2026-08-06 03:45:00', $bars[0]->ts->utc()->format('Y-m-d H:i:s'));
            $this->assertSame(100.5, $bars[0]->close);
        }
    }

    /** Fyers: exchange:symbol string, calendar-date window, response in bare epoch seconds. */
    public function test_fyers_produces_canonical_utc_bars_for_every_representative_instrument(): void
    {
        // 1785987900 == 2026-08-06 03:45:00 UTC — the same instant SmartAPI expressed as +05:30.
        $this->fakeFyers([[1785987900, 100.0, 101.0, 99.0, 100.5, 250]]);

        foreach ($this->instruments as $key => $id) {
            $bars = app(FyersCandleAcquisition::class)->fetch(
                Instrument::find($id), Granularity::M1, $this->window()
            );

            $this->assertCount(1, $bars, "fyers returned nothing for {$key}");
            $this->assertSame('2026-08-06 03:45:00', $bars[0]->ts->utc()->format('Y-m-d H:i:s'));
            $this->assertSame(100.5, $bars[0]->close);
        }
    }

    /**
     * CROSS-PROVIDER PARITY — the heart of Step 1.
     *
     * Two sources describing the same minute must produce identical canonical bars: same instant,
     * same OHLCV meaning. If they do, BarWriter treats the second as a duplicate and collapses it
     * rather than conflicting — which is what makes a second source safe to introduce at all.
     */
    public function test_both_sources_produce_identical_canonical_bars_and_collapse_not_conflict(): void
    {
        $instrument = Instrument::find($this->instruments['NSE:NIFTY:FUT:20260825']);

        $this->fakeSmartApi([['2026-08-06T09:15:00+05:30', 100.0, 101.0, 99.0, 100.5, 250]]);
        $this->fakeFyers([[1785987900, 100.0, 101.0, 99.0, 100.5, 250]]);

        $fromSmartApi = app(SmartApiCandleAcquisition::class)->fetch($instrument, Granularity::M1, $this->window());
        $fromFyers = app(FyersCandleAcquisition::class)->fetch($instrument, Granularity::M1, $this->window());

        $this->assertEquals($fromSmartApi[0]->ts->utc(), $fromFyers[0]->ts->utc(), 'same instant');
        $this->assertSame($fromSmartApi[0]->open, $fromFyers[0]->open);
        $this->assertSame($fromSmartApi[0]->high, $fromFyers[0]->high);
        $this->assertSame($fromSmartApi[0]->low, $fromFyers[0]->low);
        $this->assertSame($fromSmartApi[0]->close, $fromFyers[0]->close);

        $writer = app(BarWriter::class);
        $first = $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary, $fromSmartApi);
        $second = $writer->write($instrument, Granularity::M1, 'fyers', BarGrade::ObservedPrimary, $fromFyers);

        $this->assertSame(1, $first->counts->inserted);
        $this->assertSame(0, $second->counts->inserted, 'the second source must not duplicate the bar');
        $this->assertFalse($second->hasConflicts(), 'agreeing sources must collapse, not conflict');
        $this->assertSame(1, DB::table('instrument_bars')->count());
    }

    /**
     * A DISAGREEING second source must never overwrite a finalized canonical bar — the invariant
     * that makes multi-provider acquisition safe. The bar is historical, so it is past its
     * finalization window and immutable.
     */
    public function test_a_disagreeing_source_cannot_overwrite_a_finalized_bar(): void
    {
        $instrument = Instrument::find($this->instruments['NSE:NIFTY:FUT:20260825']);
        $ts = CarbonImmutable::parse('2026-08-06 03:45:00', 'UTC');
        $writer = app(BarWriter::class);

        $writer->write($instrument, Granularity::M1, 'smartapi', BarGrade::ObservedPrimary,
            [new Bar($ts, 100.0, 101.0, 99.0, 100.5, 250.0, null)]);

        $result = $writer->write($instrument, Granularity::M1, 'fyers', BarGrade::ObservedPrimary,
            [new Bar($ts, 100.0, 101.0, 99.0, 999.0, 250.0, null)]);

        $this->assertTrue($result->hasConflicts(), 'disagreement must be reported');
        $this->assertEqualsWithDelta(100.5, (float) DB::table('instrument_bars')->value('close'), 0.0001,
            'the stored bar must survive a second source disagreeing');
        $this->assertSame('smartapi', DB::table('instrument_bars')->value('provider'));
    }

    /** A source with no identifier for the instrument is ineligible — absence, not failure. */
    public function test_a_source_without_a_mapping_reports_unsupported_rather_than_guessing(): void
    {
        $instrument = Instrument::find($this->instruments['MCX:CRUDEOIL:FUT:20260819']);
        DB::table('provider_instrument_map')
            ->where('instrument_id', $instrument->id)->where('provider', 'fyers')->delete();

        $this->assertFalse(app(FyersCandleAcquisition::class)->supports($instrument, Granularity::M1));
        $this->assertSame([], app(FyersCandleAcquisition::class)->fetch($instrument, Granularity::M1, $this->window()));
    }

    /**
     * GLOBAL-VENDOR PROOF (§19 / Step 7 readiness).
     *
     * A Twelve Data–shaped source: not a broker, no numeric token, identifier is `SYMBOL` plus a
     * separate exchange, auth is a plain API key, timestamps arrive as epoch-UTC, and the venue is
     * NASDAQ rather than an Indian exchange. It implements the same port with no change to it, and
     * its bars reach canonical storage through the same writer.
     */
    public function test_a_global_vendor_shape_plugs_into_the_same_port_unchanged(): void
    {
        $vendor = new class implements CandleAcquisition
        {
            public function provider(): string
            {
                return 'twelvedata';
            }

            public function supports(Instrument $instrument, Granularity $granularity): bool
            {
                return DB::table('provider_instrument_map')
                    ->where('instrument_id', $instrument->id)->where('provider', 'twelvedata')
                    ->where('is_active', true)->exists();
            }

            public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
            {
                // Vendor identifier: symbol + exchange, no token. Nothing Indian, nothing F&O.
                $map = DB::table('provider_instrument_map')
                    ->where('instrument_id', $instrument->id)->where('provider', 'twelvedata')
                    ->first(['provider_symbol', 'provider_segment']);

                return $map === null ? [] : [
                    new Bar(CarbonImmutable::createFromTimestampUTC(1785987900), 100.0, 101.0, 99.0, 100.5, 250.0, null),
                ];
            }
        };

        $equity = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => null, 'exchange_segment_id' => 1,
            'kind' => 'equity', 'symbol' => 'AAPL', 'canonical_key' => 'US:AAPL:EQ',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $equity, 'provider' => 'twelvedata', 'provider_token' => null,
            'provider_symbol' => 'AAPL', 'provider_segment' => 'NASDAQ', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $registry = new CandleAcquisitionRegistry([$vendor]);
        $this->assertSame(['twelvedata'], $registry->providers());

        $instrument = Instrument::find($equity);
        $this->assertTrue($vendor->supports($instrument, Granularity::M1));

        $bars = $registry->for('twelvedata')->fetch($instrument, Granularity::M1, $this->window());
        $result = app(BarWriter::class)->write($instrument, Granularity::M1, 'twelvedata', BarGrade::ObservedPrimary, $bars);

        $this->assertSame(1, $result->counts->inserted);
        $this->assertDatabaseHas('instrument_bars', [
            'instrument_id' => $equity, 'granularity' => 'm1',
            'ts_utc' => '2026-08-06 03:45:00', 'provider' => 'twelvedata',
        ]);
    }

    /** The engine must resolve its source from policy precedence, naming no provider itself. */
    public function test_the_engine_selects_its_source_from_policy_precedence(): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'product', 'scope_id' => $this->productId, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => 60, 'history_depth_days' => 30,
            'provider_precedence' => json_encode(['fyers', 'smartapi']),
            'is_prospective_only' => false, 'is_active' => true, 'live_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->fakeFyers([[1785987900, 100.0, 101.0, 99.0, 100.5, 250]]);
        $this->fakeSmartApi([]);

        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-08-06 10:00', 'UTC'));

        // Fyers leads the precedence, so it — not SmartAPI — is recorded as the source.
        $this->assertSame('fyers', DB::table('instrument_bars')->value('provider'));
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-08-06 03:00:00', 'UTC'),
            CarbonImmutable::parse('2026-08-06 10:00:00', 'UTC'),
            Granularity::M1,
        );
    }

    /** @var list<array<int, mixed>> */
    private array $smartApiCandles = [];

    /** @var list<array<int, mixed>> */
    private array $fyersCandles = [];

    /** @param list<array<int, mixed>> $candles */
    private function fakeSmartApi(array $candles): void
    {
        $this->smartApiCandles = $candles;
        $this->registerFakes();
    }

    /** @param list<array<int, mixed>> $candles */
    private function fakeFyers(array $candles): void
    {
        $this->fyersCandles = $candles;
        $this->registerFakes();
    }

    /**
     * One registration reading mutable properties. Http::fake() keeps the FIRST stub for a URL, so
     * re-registering with a new payload is silently ignored — and setting one source's payload must
     * never clear the other's, which is exactly what broke the parity assertion first time.
     */
    private function registerFakes(): void
    {
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response(
                ['status' => true, 'data' => ['jwtToken' => 'jwt']], 200),
            'https://smartapi.test/rest/secure/angelbroking/historical/v1/getCandleData' => fn () => Http::response(
                ['status' => true, 'data' => $this->smartApiCandles], 200),
            'https://fyers-sidecar.test/*' => fn () => Http::response(['candles' => $this->fyersCandles], 200),
        ]);
    }
}
