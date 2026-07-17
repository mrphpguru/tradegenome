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
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MultiExpiryCaptureTest extends TestCase
{
    use RefreshDatabase;

    /** Seed a Kotak future + a 3-strike chain for one expiry. */
    private function seedExpiry(string $expiry): void
    {
        InstrumentMaster::firstOrCreate(
            ['source' => 'kotak', 'exchange' => 'mcx_fo', 'instrument_token' => 'F1'],
            ['symbol' => 'TESTCFUT', 'name' => 'TESTC', 'instrument_type' => 'FUTCOM', 'expiry_date' => now()->addDays(2)->toDateString()],
        );
        foreach ([90, 100, 110] as $strike) {
            foreach (['CE' => 1, 'PE' => 2] as $type => $suffix) {
                InstrumentMaster::create([
                    'source' => 'kotak', 'exchange' => 'mcx_fo',
                    'instrument_token' => $expiry.'-'.($strike * 10 + $suffix),
                    'symbol' => "TESTC{$strike}{$type}", 'name' => 'TESTC',
                    'instrument_type' => 'OPTFUT', 'option_type' => $type,
                    'strike_price' => $strike, 'expiry_date' => $expiry,
                ]);
            }
        }
    }

    private function fakeQuotes(): void
    {
        Http::fake(['*/quotes' => function ($request) {
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                $rows[] = $token === 'F1'
                    ? ['token' => 'F1', 'exchange' => 'mcx_fo', 'ltp' => 100, 'oi' => 500]
                    : ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 10, 'ltp' => 5, 'volume' => 3];
            }

            return Http::response(['quotes' => $rows], 200);
        }]);
    }

    private function kotakService(): OptionChainCaptureService
    {
        config(['brokerfeed.providers' => ['kotakneo'], 'marketdata.capture.enabled' => true]);
        $registry = new ChainCaptureProviderRegistry(
            new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5))),
            app(SmartApiChainCaptureProvider::class),
        );

        return new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);
    }

    public function test_default_captures_only_the_nearest_expiry(): void
    {
        $near = now()->addDays(5)->toDateString();
        $far = now()->addDays(12)->toDateString();
        $this->seedExpiry($near);
        $this->seedExpiry($far);
        $this->fakeQuotes();

        config(['marketdata.capture.underlyings' => [
            ['name' => 'TESTC', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);

        $this->kotakService()->captureAll(force: true);

        $this->assertSame(1, OptionChainCapture::count());
        $this->assertSame($near, OptionChainCapture::first()->expiry_date->toDateString());
    }

    public function test_expiry_count_captures_the_next_n_expiries(): void
    {
        $near = now()->addDays(5)->toDateString();
        $far = now()->addDays(12)->toDateString();
        $this->seedExpiry($near);
        $this->seedExpiry($far);
        $this->fakeQuotes();

        config(['marketdata.capture.underlyings' => [
            ['name' => 'TESTC', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx', 'expiry_count' => 2],
        ]]);

        $this->kotakService()->captureAll(force: true);

        $this->assertSame(2, OptionChainCapture::count());
        $this->assertEqualsCanonicalizing(
            [$near, $far],
            OptionChainCapture::pluck('expiry_date')->map(fn ($d) => $d->toDateString())->all(),
        );
    }

    public function test_next_expiries_lists_the_next_n_nearest_first(): void
    {
        $near = now()->addDays(5)->toDateString();
        $far = now()->addDays(12)->toDateString();
        $this->seedExpiry($far);   // seed out of order to prove sorting
        $this->seedExpiry($near);

        $provider = new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://x', 's', 1)));
        $expiries = $provider->nextExpiries(['name' => 'TESTC', 'opt' => 'mcx_fo'], 5);

        $this->assertSame([$near, $far], $expiries);
    }

    public function test_provider_preference_puts_that_provider_first(): void
    {
        $chain = fn (string $spec) => new CapturedChain(
            underlying: 'NIFTY', segment: 'nse_fo', expiry: now()->addDays(3)->toDateString(),
            futureRef: 100.0, futureOi: 1, atm: 100.0,
            rows: [['strike' => 100.0, 'ce_oi' => 1, 'ce_ltp' => 1.0, 'ce_volume' => 0, 'pe_oi' => 1, 'pe_ltp' => 1.0, 'pe_volume' => 0]],
            quotedLegs: 2, status: 'ok',
        );
        $make = fn (string $src) => new class($src, $chain) implements ChainCaptureProvider
        {
            public function __construct(private string $src, private $chain) {}

            public function source(): string
            {
                return $this->src;
            }

            public function captureChain(array $spec): ?CapturedChain
            {
                return ($this->chain)($this->src);
            }
        };
        $registry = new class($make('kotak'), $make('smartapi')) extends ChainCaptureProviderRegistry
        {
            public function __construct(private ChainCaptureProvider $a, private ChainCaptureProvider $b) {}

            public function ordered(): array
            {
                return [$this->a, $this->b];   // kotak first by default
            }
        };
        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder);
        $spec = ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'];

        $this->assertSame('kotak', $service->captureUnderlying($spec)['source']);
        $this->assertSame('smartapi', $service->captureUnderlying($spec, null, 'smartapi')['source']);
    }
}
