<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Contracts\ChainCaptureProvider;
use App\Domain\MarketData\DTOs\CapturedChain;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;
use App\Domain\MarketData\Services\ChainCaptureProviderRegistry;
use App\Domain\MarketData\Services\DailyBaselineRecorder;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OptionChainCaptureServiceTest extends TestCase
{
    use RefreshDatabase;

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
            new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5))),
            app(SmartApiChainCaptureProvider::class),
        );
        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);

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

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);

        $result = $service->captureUnderlying(['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('smartapi', $result['source']);
        $this->assertSame('smartapi', OptionChainCapture::firstOrFail()->source);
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

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);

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

        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);

        $result = $service->captureUnderlying(['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('smartapi', $result['source']);
        $this->assertSame('smartapi', OptionChainCapture::firstOrFail()->source);
    }
}
