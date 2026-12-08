<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\FyersChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;
use App\Domain\MarketData\Services\ChainCaptureProviderRegistry;
use App\Domain\MarketData\Services\DailyBaselineRecorder;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Per-expiry strike scope (`selector.capture.expiry_scopes`).
 *
 * The onboard page lets an operator hold the front month in full while keeping later expiries
 * narrow. These tests exist because the strike controls used to be purely cosmetic — stored in
 * the selector and never read by capture.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 */
class OptionChainStrikeScopeTest extends TestCase
{
    use RefreshDatabase;

    /** Strikes 70…130 step 10, front future at 100 → ATM is 100. */
    private const STRIKES = [70, 80, 90, 100, 110, 120, 130];

    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.capture.legacy_config_fallback' => true]);
        config(['brokerfeed.providers' => ['kotakneo']]);

        $expiry = now()->addDays(5)->toDateString();

        InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'mcx_fo', 'instrument_token' => 'F1',
            'symbol' => 'TESTC30JUN26FUT', 'name' => 'TESTC', 'instrument_type' => 'FUTCOM',
            'expiry_date' => $expiry,
        ]);

        foreach (self::STRIKES as $strike) {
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
                $rows[] = $token === 'F1'
                    ? ['token' => 'F1', 'exchange' => 'mcx_fo', 'ltp' => 100, 'oi' => 500]
                    : ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 10, 'ltp' => 5, 'volume' => 3];
            }

            return Http::response(['quotes' => $rows], 200);
        }]);
    }

    public function test_a_band_scope_keeps_only_strikes_around_the_atm(): void
    {
        $result = $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 1]);

        // ATM plus one strike each side: 90 / 100 / 110.
        $this->assertSame(3, $result['strikes']);
        $this->assertSame(6, $result['legs']);
        $this->assertEqualsCanonicalizing(
            ['90.0000', '100.0000', '110.0000'],
            OptionChainCapture::with('strikes')->firstOrFail()->strikes->pluck('strike')->all(),
        );
    }

    public function test_a_wider_band_keeps_more_strikes(): void
    {
        $this->assertSame(5, $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 2])['strikes']);
    }

    /** Owner 8 Dec 2026: an open position's strike outside the band widens it to reach that strike. */
    public function test_an_open_position_strike_outside_the_band_widens_it(): void
    {
        $atm2 = $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 2])['strikes'];
        $held = $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 2, 'include_strikes' => [self::STRIKES[0]]])['strikes'];
        $this->assertSame(5, $atm2);
        $this->assertGreaterThan($atm2, $held, 'the band reaches the held strike');
    }

    public function test_a_band_wider_than_the_board_keeps_everything(): void
    {
        $this->assertSame(count(self::STRIKES), $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 99])['strikes']);
    }

    public function test_a_full_chain_scope_keeps_the_whole_board(): void
    {
        $this->assertSame(count(self::STRIKES), $this->capture(['strike_mode' => 'full_chain'])['strikes']);
    }

    /** Policies predating per-expiry scopes must capture exactly as they always did. */
    public function test_no_scope_keeps_the_whole_board(): void
    {
        $this->assertSame(count(self::STRIKES), $this->capture(null)['strikes']);
    }

    /**
     * Failing open matters more than saving storage: strikes that were never captured cannot be
     * recovered from any provider afterwards.
     */
    public function test_an_unresolvable_atm_keeps_the_whole_board(): void
    {
        InstrumentMaster::where('instrument_token', 'F1')->delete();

        $this->assertSame(count(self::STRIKES), $this->capture(['strike_mode' => 'atm_band', 'atm_band' => 1])['strikes']);
    }

    /** @param array<string, mixed>|null $scope */
    private function capture(?array $scope): array
    {
        $spec = ['name' => 'TESTC', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'];
        if ($scope !== null) {
            $spec['strike_scope'] = $scope;
        }

        $registry = new ChainCaptureProviderRegistry(
            new KotakChainCaptureProvider(
                new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5)),
                app(SpotReferenceResolver::class),
            ),
            app(SmartApiChainCaptureProvider::class),
            app(FyersChainCaptureProvider::class),
        );

        $service = new OptionChainCaptureService(
            $registry,
            new MarketSession,
            new DailyBaselineRecorder,
            app(SpotReferenceResolver::class),
            app(ActiveCollectionCatalog::class),
            app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class),
        );

        return $service->captureUnderlying($spec);
    }
}
