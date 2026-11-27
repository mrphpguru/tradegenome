<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Providers\FyersChainCaptureProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;
use App\Domain\MarketData\Services\ChainCaptureProviderRegistry;
use App\Domain\MarketData\Services\DailyBaselineRecorder;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OptionChainCaptureServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Pre-seed fixture style: these tests drive capture via config underlyings.
        config(['marketdata.capture.legacy_config_fallback' => true]);
    }

    public function test_captures_full_chain_with_raw_oi_and_atm(): void
    {
        config(['brokerfeed.providers' => ['kotakneo']]);   // exercise the Kotak provider
        $expiry = now()->addDays(5)->toDateString();

        // Front future (token F1) for the ATM reference at ~100.
        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'mcx_fo', 'instrument_token' => 'F1',
            'symbol' => 'TESTC30JUN26FUT', 'name' => 'TESTC', 'instrument_type' => 'FUTCOM',
            'expiry_date' => $expiry,
        ]);

        // Strikes 90/100/110, CE token …1, PE token …2.
        foreach ([90, 100, 110] as $strike) {
            foreach (['CE' => 1, 'PE' => 2] as $type => $suffix) {
                InstrumentMaster::create([
                    'source' => 'kotak', 'exchange' => 'mcx_fo',
                    'instrument_token' => (string) ($strike * 10 + $suffix),
                    'symbol' => "TESTC{$strike}{$type}", 'name' => 'TESTC',
                    'instrument_type' => 'OPTFUT', 'option_type' => $type,
                    'strike_price' => $strike, 'expiry_date' => $expiry,
                ]);
            }
        }

        Http::fake(['*/quotes' => function ($request) {
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                $rows[] = match (true) {
                    $token === 'F1' => ['token' => 'F1', 'exchange' => 'mcx_fo', 'ltp' => 100, 'oi' => 500],
                    str_ends_with($token, '1') => ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 10, 'ltp' => 5, 'volume' => 3],
                    default => ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 20, 'ltp' => 7, 'volume' => 4],
                };
            }

            return Http::response(['quotes' => $rows], 200);
        }]);

        $registry = new ChainCaptureProviderRegistry(
            new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5)), app(SpotReferenceResolver::class)),
            app(SmartApiChainCaptureProvider::class),
            app(FyersChainCaptureProvider::class),
        );
        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        $result = $service->captureUnderlying(['name' => 'TESTC', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame(6, $result['legs']);
        $this->assertSame(3, $result['strikes']);
        $this->assertSame('kotak', $result['source']);

        $capture = OptionChainCapture::with('strikes')->firstOrFail();
        $this->assertSame('kotak', $capture->source);
        $this->assertSame('TESTC', $capture->underlying);
        $this->assertSame($expiry, $capture->expiry_date->toDateString());
        $this->assertSame('100.0000', $capture->atm_strike);
        $this->assertSame('100.0000', $capture->future_ref);
        $this->assertSame(500, $capture->future_oi);
        $this->assertCount(3, $capture->strikes);

        $atm = $capture->strikes->firstWhere('strike', '100.0000');
        $this->assertSame(10, $atm->ce_oi);
        $this->assertSame(20, $atm->pe_oi);
        $this->assertSame('5.0000', $atm->ce_ltp);
        $this->assertSame(4, $atm->pe_volume);

        // MF-15: MCX has no spot instrument — spot_ref must stay null, never a guess.
        $this->assertNull($capture->spot_ref);
        $this->assertNull($capture->basis());
    }

    public function test_stamps_spot_ref_alongside_future_ref_for_an_index_underlying_kotak(): void
    {
        config(['brokerfeed.providers' => ['kotakneo']]);
        $expiry = now()->addDays(5)->toDateString();

        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'nse_fo', 'instrument_token' => 'F1',
            'symbol' => 'TESTI30JUN26FUT', 'name' => 'TESTI', 'instrument_type' => 'FUTIDX',
            'expiry_date' => $expiry,
        ]);
        // The cash-market spot row: no option_type, no expiry_date, exchange = nse_cm.
        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'nse_cm', 'instrument_token' => 'IDX1',
            'symbol' => 'TESTI', 'name' => 'TESTI',
        ]);
        foreach ([90, 100, 110] as $strike) {
            foreach (['CE' => 1, 'PE' => 2] as $type => $suffix) {
                InstrumentMaster::create([
                    'source' => 'kotak', 'exchange' => 'nse_fo',
                    'instrument_token' => (string) ($strike * 10 + $suffix),
                    'symbol' => "TESTI{$strike}{$type}", 'name' => 'TESTI',
                    'instrument_type' => 'OPTIDX', 'option_type' => $type,
                    'strike_price' => $strike, 'expiry_date' => $expiry,
                ]);
            }
        }

        Http::fake(['*/quotes' => function ($request) {
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                $rows[] = match (true) {
                    $token === 'F1' => ['token' => 'F1', 'exchange' => 'nse_fo', 'ltp' => 102, 'oi' => 500],
                    $token === 'IDX1' => ['token' => 'IDX1', 'exchange' => 'nse_cm', 'ltp' => 100],
                    default => ['token' => $token, 'exchange' => 'nse_fo', 'oi' => 10, 'ltp' => 5, 'volume' => 3],
                };
            }

            return Http::response(['quotes' => $rows], 200);
        }]);

        $registry = new ChainCaptureProviderRegistry(
            new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5)), app(SpotReferenceResolver::class)),
            app(SmartApiChainCaptureProvider::class),
            app(FyersChainCaptureProvider::class),
        );
        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        $service->captureUnderlying(['name' => 'TESTI', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nifty']);

        $capture = OptionChainCapture::firstOrFail();
        $this->assertSame('102.0000', $capture->future_ref);
        $this->assertSame('100.0000', $capture->spot_ref);
        $this->assertSame(2.0, $capture->basis());   // future_ref - spot_ref = 102 - 100
    }

    public function test_fails_over_to_the_next_provider_and_stamps_its_source(): void
    {
        // Primary can't fill (returns null) → service falls over to the secondary and persists
        // the capture tagged with the secondary's source. Proves per-underlying failover +
        // dynamic provenance without needing a second real broker integration.
        $down = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return null;
            }
        };

        $up = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'smartapi';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: now()->addDays(3)->toDateString(),
                    futureRef: 100.0, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($down, $up) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $a, private readonly ChainCaptureProvider $b) {}

            public function ordered(): array
            {
                return [$this->a, $this->b];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        $result = $service->captureUnderlying(['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('smartapi', $result['source']);
        $this->assertSame('smartapi', OptionChainCapture::firstOrFail()->source);
    }

    public function test_one_cycle_stamps_one_minute_even_when_chains_straddle_the_boundary(): void
    {
        // Regression for the GOLD minute-straddle (live evidence 2026-07-15): chains are fetched
        // serially, so with both markets open the cycle spanned ~53s and the LAST underlying landed
        // at :52-:59. A per-chain now() then pushed it into the next minute whenever the cycle
        // started late, double-booking one minute and emptying its neighbour — GOLD read ~85% while
        // every capture had succeeded. Here the cycle starts at :55 and each chain burns 20s, so a
        // per-chain now() would scatter these across three different minutes.
        config(['marketdata.capture.underlyings' => [
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'CRUDEOIL',   'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['name' => 'GOLD',       'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);

        $provider = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                Carbon::setTestNow(Carbon::now()->addSeconds(20));  // serial fetch cost

                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: '2026-08-05',
                    futureRef: 100.0, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($provider) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $p) {}

            public function ordered(): array
            {
                return [$this->p];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        Carbon::setTestNow('2026-07-15 10:00:55');   // cycle starts 5s before the boundary
        $service->captureAll(force: true, sessionFilter: 'mcx');

        // All three belong to the 10:00 snapshot, though they landed at 10:01:15, 10:01:35, 10:01:55.
        $stamps = OptionChainCapture::pluck('captured_at')->map(fn ($t) => $t->format('Y-m-d H:i:s'))->unique()->values();
        $this->assertCount(1, $stamps, 'a cycle must produce exactly one captured_at across all underlyings');
        $this->assertSame('2026-07-15 10:00:00', $stamps->first());
        $this->assertSame(3, OptionChainCapture::count());

        Carbon::setTestNow();
    }

    public function test_recapturing_the_same_minute_replaces_rather_than_duplicating(): void
    {
        // Minute-truncated captured_at makes a same-minute repeat (forced manual run alongside the
        // scheduler) collide on capture_unique, where second-precision never did. It must overwrite
        // idempotently — not throw, and not double the strike rows.
        config(['marketdata.capture.underlyings' => [
            ['name' => 'GOLD', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);

        $provider = new class implements ChainCaptureProvider
        {
            public int $ref = 100;

            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: '2026-08-05',
                    futureRef: (float) $this->ref, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($provider) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $p) {}

            public function ordered(): array
            {
                return [$this->p];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        Carbon::setTestNow('2026-07-15 10:00:10');
        $service->captureAll(force: true, sessionFilter: 'mcx');

        $provider->ref = 141;
        Carbon::setTestNow('2026-07-15 10:00:50');   // same minute, later second
        $service->captureAll(force: true, sessionFilter: 'mcx');

        $this->assertSame(1, OptionChainCapture::count(), 'same-minute re-capture must not create a second row');
        $capture = OptionChainCapture::with('strikes')->firstOrFail();
        $this->assertSame(1, $capture->strikes->count(), 'strikes must be replaced, not appended');
        $this->assertSame('141.0000', $capture->future_ref, 'newest read wins');

        Carbon::setTestNow();
    }

    public function test_two_brokers_for_the_same_minute_keep_one_board_the_fuller_one(): void
    {
        // 23 Nov 2026 14:49 IST: a deploy rebuilt the config cache mid-minute and the same minute ran on Kotak AND
        // SmartAPI, storing two boards. One live board per (underlying, expiry, minute), whichever broker.
        config(['marketdata.capture.underlyings' => [
            ['name' => 'GOLD', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);
        $make = fn (string $src, int $legs) => new class($src, $legs) implements ChainCaptureProvider
        {
            public function __construct(private string $src, private int $legs) {}

            public function source(): string
            {
                return $this->src;
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                $rows = array_map(fn ($i) => ['strike' => 100.0 + $i, 'ce_oi' => 1, 'ce_ltp' => 1.0, 'ce_volume' => 1, 'pe_oi' => 1, 'pe_ltp' => 1.0, 'pe_volume' => 1], range(1, intdiv($this->legs, 2)));

                return new CapturedChain(underlying: $spec['name'], segment: $spec['opt'], expiry: '2026-08-05',
                    futureRef: 100.0, futureOi: 50, atm: 100.0, rows: $rows, quotedLegs: $this->legs, status: 'ok');
            }
        };
        $service = fn (ChainCaptureProvider $p) => new OptionChainCaptureService(new class($p) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $p) {}

            public function ordered(): array
            {
                return [$this->p];
            }
        }, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        Carbon::setTestNow('2026-07-15 10:00:10');
        $service($make('smartapi', 4))->captureAll(force: true, sessionFilter: 'mcx');
        Carbon::setTestNow('2026-07-15 10:00:20');
        $service($make('kotak', 4))->captureAll(force: true, sessionFilter: 'mcx');   // another broker: the first stays
        $this->assertSame(1, OptionChainCapture::count());
        $this->assertSame('smartapi', OptionChainCapture::first()->source);

        Carbon::setTestNow('2026-07-15 10:00:30');
        $service($make('kotak', 8))->captureAll(force: true, sessionFilter: 'mcx');   // even fuller: never overwrites (doc 18)
        $this->assertSame(1, OptionChainCapture::count());
        $this->assertSame('smartapi', OptionChainCapture::first()->source);
        // the second broker's board is kept as a spare beside it, once per broker per minute
        $this->assertSame(['kotak'], DB::table('option_chain_spare_captures')->pluck('source')->all());
        $this->assertSame(8, (int) DB::table('option_chain_spare_captures')->value('leg_count'));
        $this->assertSame(4, DB::table('option_chain_spare_strikes')->count(), 'spare strikes replaced, not appended');

        OptionChainCapture::create(['underlying' => 'GOLD', 'exchange' => 'mcx_fo', 'expiry_date' => '2026-08-05',
            'captured_at' => '2026-07-15 10:01:00', 'source' => 'bhavcopy', 'leg_count' => 2, 'status' => 'ok']);
        Carbon::setTestNow('2026-07-15 10:01:05');
        $service($make('smartapi', 4))->captureAll(force: true, sessionFilter: 'mcx');  // bhavcopy is never matched
        $this->assertSame(2, OptionChainCapture::where('captured_at', '2026-07-15 10:01:00')->count());

        Carbon::setTestNow();
    }

    public function test_single_stock_session_sweeps_independently_of_the_index_cycle(): void
    {
        // nse_stk exists so single-stock F&O captures as its own scheduled run. Each stock is
        // ~200 legs (RELIANCE 208, TCS 206 — comparable to NIFTY's 202), so folding them into
        // 'nse' would push that serial cycle past the 60s cadence and withoutOverlapping would
        // drop every other minute — the 2026-07-08 GOLD/SILVER overrun. The guarantee under test
        // is isolation: a nse_stk sweep must never touch an index underlying, and vice versa.
        config(['marketdata.capture.underlyings' => [
            ['name' => 'NIFTY',    'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'RELIANCE', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk'],
            ['name' => 'TCS',      'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTSTK'], 'session' => 'nse_stk'],
            ['name' => 'GOLD',     'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);

        $provider = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: '2026-07-28',
                    futureRef: 100.0, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($provider) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $p) {}

            public function ordered(): array
            {
                return [$this->p];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        Carbon::setTestNow('2026-07-16 10:00:00');
        $stk = $service->captureAll(force: true, sessionFilter: 'nse_stk');
        $this->assertSame(['RELIANCE', 'TCS'], array_column($stk, 'underlying'));

        Carbon::setTestNow('2026-07-16 10:01:00');
        $idx = $service->captureAll(force: true, sessionFilter: 'nse');
        $this->assertSame(['NIFTY'], array_column($idx, 'underlying'), 'the index run must not pick up stocks');

        Carbon::setTestNow();
    }

    public function test_single_stock_session_is_open_on_nse_index_hours(): void
    {
        // nse_stk shares the NSE clock; a new session key silently missing from MarketSession::WINDOWS
        // would return isOpen=false forever and capture nothing without erroring.
        $session = new MarketSession;

        $mid = CarbonImmutable::parse('2026-07-16 12:00:00', 'Asia/Kolkata');   // Thursday, mid-session
        $this->assertTrue($session->isOpen('nse_stk', $mid));
        $this->assertSame($session->sessionMinutes('nse'), $session->sessionMinutes('nse_stk'));

        $preOpen = CarbonImmutable::parse('2026-07-16 09:00:00', 'Asia/Kolkata');
        $this->assertFalse($session->isOpen('nse_stk', $preOpen), 'stocks must not capture before the 09:15 bell');

        $weekend = CarbonImmutable::parse('2026-07-18 12:00:00', 'Asia/Kolkata');   // Saturday
        $this->assertFalse($session->isOpen('nse_stk', $weekend));
    }

    public function test_session_filter_restricts_the_sweep_to_one_market(): void
    {
        // The scheduler runs NSE and MCX as two concurrent commands so neither serial
        // cycle overruns the 1-min cadence. captureAll(force, 'mcx') must therefore only
        // touch mcx-session underlyings and leave nse ones for the other run.
        config(['marketdata.capture.underlyings' => [
            ['name' => 'NIFTY',    'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'CRUDEOIL', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);

        $provider = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: now()->addDays(3)->toDateString(),
                    futureRef: 100.0, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($provider) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $p) {}

            public function ordered(): array
            {
                return [$this->p];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        // force=true bypasses market-hours gating so only the session filter is under test.
        // Advance the clock between sweeps so re-capturing an underlying doesn't collide on the
        // (underlying, expiry, captured_at, source) unique key.
        Carbon::setTestNow('2026-07-13 10:00:00');
        $mcx = $service->captureAll(force: true, sessionFilter: 'mcx');
        $this->assertSame(['CRUDEOIL'], array_column($mcx, 'underlying'));

        Carbon::setTestNow('2026-07-13 10:01:00');
        $nse = $service->captureAll(force: true, sessionFilter: 'nse');
        $this->assertSame(['NIFTY'], array_column($nse, 'underlying'));

        Carbon::setTestNow('2026-07-13 10:02:00');
        $all = $service->captureAll(force: true);
        $this->assertSame(['NIFTY', 'CRUDEOIL'], array_column($all, 'underlying'));

        Carbon::setTestNow();
    }

    public function test_fails_over_when_the_primary_provider_throws(): void
    {
        // Production defect regression: a Neo sidecar timeout surfaces as a thrown
        // ConnectionException (cURL 28), NOT a null/failed chain. Before the fix that exception
        // threw past the failover loop and left a permanent minute-gap; now it must be caught and
        // treated as "this source failed" so SmartAPI still fills the capture.
        $throwing = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'kotak';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }
        };

        $up = new class implements ChainCaptureProvider
        {
            public function source(): string
            {
                return 'smartapi';
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return new CapturedChain(
                    underlying: $spec['name'], segment: $spec['opt'], expiry: now()->addDays(3)->toDateString(),
                    futureRef: 100.0, futureOi: 50, atm: 100.0,
                    rows: [['strike' => 100.0, 'ce_oi' => 11, 'ce_ltp' => 1.0, 'ce_volume' => 2, 'pe_oi' => 22, 'pe_ltp' => 2.0, 'pe_volume' => 3]],
                    quotedLegs: 2, status: 'ok',
                );
            }
        };

        $registry = new class($throwing, $up) extends ChainCaptureProviderRegistry
        {
            public function __construct(private readonly ChainCaptureProvider $a, private readonly ChainCaptureProvider $b) {}

            public function ordered(): array
            {
                return [$this->a, $this->b];
            }
        };

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));

        $result = $service->captureUnderlying(['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('smartapi', $result['source']);
        $this->assertSame('smartapi', OptionChainCapture::firstOrFail()->source);
    }
}
