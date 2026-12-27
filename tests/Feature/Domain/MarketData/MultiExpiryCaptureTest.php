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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MultiExpiryCaptureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.capture.legacy_config_fallback' => true]);
    }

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
            new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5)), app(SpotReferenceResolver::class)),
            app(SmartApiChainCaptureProvider::class),
            app(FyersChainCaptureProvider::class),
        );

        return new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));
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

        $provider = new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://x', 's', 1)), app(SpotReferenceResolver::class));
        $expiries = $provider->nextExpiries(['name' => 'TESTC', 'opt' => 'mcx_fo'], 5);

        $this->assertSame([$near, $far], $expiries);
    }

    /** Seed just the expiry rows (a future + one CE) so nextExpiries sees these dates. */
    private function seedExpiryDates(array $dates): void
    {
        foreach ($dates as $i => $d) {
            InstrumentMaster::create([
                'source' => 'kotak', 'exchange' => 'nse_fo', 'instrument_token' => 'PIN'.$i,
                'symbol' => 'PINCE'.$i, 'name' => 'PIN', 'instrument_type' => 'OPTIDX',
                'option_type' => 'CE', 'strike_price' => 100, 'expiry_date' => $d,
            ]);
        }
    }

    public function test_monthly_pinned_keeps_the_monthly_and_drops_the_4th_weekly(): void
    {
        // A 5-weekly month: wk1..wk4 then the monthly (last of month = wk5), then next-month weeklies.
        // 'next' by date would take wk1..wk4; 'monthly_pinned' must take {monthly, wk1, wk2, wk3}.
        $y = now()->addYear()->year;   // safely future
        $this->seedExpiryDates([
            "$y-01-02", "$y-01-09", "$y-01-16", "$y-01-23", "$y-01-30", // Jan weeklies; 01-30 = monthly
            "$y-02-06", "$y-02-13",
        ]);
        $provider = new KotakChainCaptureProvider(new KotakQuoteProvider(new KotakNeoSidecarClient('http://x', 's', 1)), app(SpotReferenceResolver::class));
        $spec = ['name' => 'PIN', 'opt' => 'nse_fo'];

        $this->assertSame(["$y-01-02", "$y-01-09", "$y-01-16", "$y-01-23"], $provider->nextExpiries($spec, 4, 'next'));
        $this->assertSame(["$y-01-02", "$y-01-09", "$y-01-16", "$y-01-30"], $provider->nextExpiries($spec, 4, 'monthly_pinned'));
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
        $service = new OptionChainCaptureService($registry, new MarketSession, new DailyBaselineRecorder, app(SpotReferenceResolver::class), app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));
        $spec = ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'];

        $this->assertSame('kotak', $service->captureUnderlying($spec)['source']);
        $this->assertSame('smartapi', $service->captureUnderlying($spec, null, 'smartapi')['source']);
    }

    /** Owner 8 Dec 2026: the 3 nearest + quarterly + monthly in ONE list — each expiry once, at the wider setting, tagged. */
    public function test_quarterly_and_monthly_merge_with_the_nearest_without_duplicates(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-08 05:00:00');
        CarbonImmutable::setTestNow('2026-12-08 05:00:00');
        $this->seedExpiryDates(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29', '2027-01-25', '2027-03-30', '2027-06-29']);
        \App\Domain\MarketData\Services\HeldContracts::flush();
        $spec = ['name' => 'PIN', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse', 'expiry_mode' => 'next',
            'expiry_count' => 3, 'expiry_scopes' => [['slot' => 1, 'strike_mode' => 'full_chain'], ['slot' => 2, 'strike_mode' => 'atm_band', 'atm_band' => 10],
                ['slot' => 3, 'strike_mode' => 'atm_band', 'atm_band' => 10]],
            'quarterly' => ['on' => true, 'atm_band' => 20], 'monthly' => ['on' => true, 'atm_band' => 20]];

        $plan = $this->kotakService()->plannedExpiries($spec);
        $dates = array_column($plan, 0);

        $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29', '2027-01-25', '2027-03-30'], $dates, 'each expiry once, nearest first');
        $by = array_combine($dates, array_column($plan, 1));
        $this->assertSame('full_chain', $by['2026-12-08']['strike_mode']);
        $this->assertSame('nearest', $by['2026-12-08']['rules']);
        $this->assertSame(10, $by['2026-12-22']['atm_band']);          // nearest slot 3 (no extra rule asks for it)
        $this->assertSame('quarterly,monthly', $by['2026-12-29']['rules']);  // asked twice, stored once
        $this->assertSame(20, $by['2026-12-29']['atm_band']);
        $this->assertSame('quarterly', $by['2027-03-30']['rules']);
        $this->assertSame('monthly', $by['2027-01-25']['rules']);
    }

    public function test_an_expiry_in_the_nearest_and_the_quarterly_keeps_the_wider_board(): void
    {
        CarbonImmutable::setTestNow('2026-12-23 05:00:00');
        \Illuminate\Support\Carbon::setTestNow('2026-12-23 05:00:00');
        $this->seedExpiryDates(['2026-12-23', '2026-12-29', '2027-01-05', '2027-03-30']);
        \App\Domain\MarketData\Services\HeldContracts::flush();
        $spec = ['name' => 'PIN', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse', 'expiry_mode' => 'next',
            'expiry_count' => 3, 'expiry_scopes' => [['slot' => 1, 'strike_mode' => 'full_chain'], ['slot' => 2, 'strike_mode' => 'full_chain'],
                ['slot' => 3, 'strike_mode' => 'atm_band', 'atm_band' => 10]],
            'quarterly' => ['on' => true, 'atm_band' => 20]];

        $plan = $this->kotakService()->plannedExpiries($spec);
        $by = array_combine(array_column($plan, 0), array_column($plan, 1));

        $this->assertSame(['2026-12-23', '2026-12-29', '2027-01-05', '2027-03-30'], array_keys($by));
        $this->assertSame('full_chain', $by['2026-12-29']['strike_mode'], 'all strikes beats ±20');
        $this->assertSame('nearest,quarterly', $by['2026-12-29']['rules']);
    }

    /** Owner 28 Dec 2026: a builder rule on paper can hold its strikes for weeks; the capture must keep storing them. */
    public function test_the_strikes_of_a_builder_rules_open_paper_trade_are_held(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-28 05:00:00');
        $dir = storage_path('bot-sentinel/legs/feed');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
        $file = $dir.'/v99999__mcx_natgas.json';
        $leg = fn (float $k, string $e) => ['strike' => $k, 'expiry' => $e, 'kind' => 'CE'];
        file_put_contents($file, json_encode(['underlying' => 'mcx_natgas', 'trades' => ['a' => ['status' => 'open', 'legs' => [$leg(330, '2027-01-22'), ['strike' => null, 'expiry' => '2027-01-26', 'kind' => 'FUT']]],
            'b' => ['status' => 'win', 'legs' => [$leg(300, '2027-01-22')]]]]));
        \App\Domain\MarketData\Services\HeldContracts::flush();
        try {
            $this->assertSame(['2027-01-22' => [330.0]], \App\Domain\MarketData\Services\HeldContracts::forUnderlying('NATURALGAS'));
        } finally {
            unlink($file);
            \App\Domain\MarketData\Services\HeldContracts::flush();
        }
    }
}
