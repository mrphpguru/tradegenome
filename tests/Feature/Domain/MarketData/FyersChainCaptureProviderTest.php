<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\Fyers\FyersSidecarClient;
use App\Domain\MarketData\Providers\FyersChainCaptureProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * FyersChainCaptureProvider is NOT YET LIVE-VERIFIED (docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md
 * §7B) — these tests pin the response shape this class was built against (third-party-sourced, not
 * an official/confirmed sample) so a future live-verification pass has a concrete, changeable target
 * rather than a black box.
 */
class FyersChainCaptureProviderTest extends TestCase
{
    use RefreshDatabase;

    private function provider(): FyersChainCaptureProvider
    {
        config(['fyers.sidecar_url' => 'https://fyers-sidecar.test', 'fyers.sidecar_secret' => 'shhh']);

        return new FyersChainCaptureProvider(new FyersSidecarClient('https://fyers-sidecar.test', 'shhh'), app(SpotReferenceResolver::class));
    }

    private function fakeChain(array $rows, ?array $expiryData = null): void
    {
        $expiryData ??= [['date' => '25-08-2026', 'expiry' => '1787652000'], ['date' => '29-09-2026', 'expiry' => '1790676000']];
        Http::fake(['https://fyers-sidecar.test/optionchain*' => Http::response([
            'code' => 200, 's' => 'ok', 'message' => '',
            'data' => ['callOi' => 100, 'putOi' => 100, 'optionsChain' => $rows, 'expiryData' => $expiryData],
        ], 200)]);
    }

    public function test_returns_null_when_underlying_has_no_symbol_mapping(): void
    {
        config(['fyers.chain_capture.underlyings' => []]);

        $result = $this->provider()->captureChain(['name' => 'UNKNOWN', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa']);

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public function test_folds_index_row_and_strikes_when_expiry_is_supplied(): void
    {
        $this->fakeChain([
            ['symbol' => 'NSE:FINNIFTY-INDEX', 'option_type' => '', 'ltp' => 20500, 'strike_price' => -1],
            ['symbol' => 'NSE:FINNIFTY25AUG20500CE', 'option_type' => 'CE', 'strike_price' => 20500, 'ltp' => 120, 'oi' => 5000, 'volume' => 300],
            ['symbol' => 'NSE:FINNIFTY25AUG20500PE', 'option_type' => 'PE', 'strike_price' => 20500, 'ltp' => 110, 'oi' => 4500, 'volume' => 280],
            ['symbol' => 'NSE:FINNIFTY25AUG20600CE', 'option_type' => 'CE', 'strike_price' => 20600, 'ltp' => 80, 'oi' => 3000, 'volume' => 150],
            ['symbol' => 'NSE:FINNIFTY25AUG20600PE', 'option_type' => 'PE', 'strike_price' => 20600, 'ltp' => 160, 'oi' => 3200, 'volume' => 170],
        ]);

        $chain = $this->provider()->captureChain([
            'name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa',
            'expiry' => '2026-08-25',
        ]);

        $this->assertNotNull($chain);
        $this->assertSame('ok', $chain->status);
        $this->assertSame(20500.0, $chain->spotRef);
        $this->assertNull($chain->futureRef);   // Fyers's chain call has no separate future leg
        $this->assertSame(20500.0, $chain->atm); // nearest strike to spot
        $this->assertCount(2, $chain->rows);

        $atmRow = collect($chain->rows)->firstWhere('strike', 20500.0);
        $this->assertSame(5000, $atmRow['ce_oi']);
        $this->assertSame(4500, $atmRow['pe_oi']);
        $this->assertSame(120.0, $atmRow['ce_ltp']);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/optionchain')
            && ($r['symbol'] ?? null) === 'NSE:FINNIFTY-INDEX');
    }

    /** 27 Nov 2026: Fyers lists its expiries (data.expiryData); the front one labels the chain, never a guess. */
    public function test_the_front_expiry_comes_from_fyers_own_expiry_list(): void
    {
        $this->fakeChain([
            ['symbol' => 'NSE:FINNIFTY-INDEX', 'option_type' => '', 'ltp' => 20500, 'strike_price' => -1],
            ['symbol' => 'NSE:FINNIFTY25AUG20500CE', 'option_type' => 'CE', 'strike_price' => 20500, 'ltp' => 120, 'oi' => 5000, 'volume' => 300],
        ]);

        $chain = $this->provider()->captureChain(['name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa']);

        $this->assertSame('2026-08-25', $chain->expiry);
    }

    public function test_a_later_expiry_is_asked_by_its_timestamp_and_an_unlisted_one_refused(): void
    {
        $this->fakeChain([['symbol' => 'X', 'option_type' => 'CE', 'strike_price' => 20500, 'ltp' => 120, 'oi' => 5000, 'volume' => 300]]);
        $spec = ['name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa'];

        $chain = $this->provider()->captureChain(['expiry' => '2026-09-29'] + $spec);
        $this->assertSame('2026-09-29', $chain->expiry);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/optionchain') && ($r['timestamp'] ?? '') === '1790676000');

        $this->assertNull($this->provider()->captureChain(['expiry' => '2026-10-27'] + $spec), 'never relabel another expiry');
    }

    public function test_returns_null_when_fyers_lists_no_expiry_and_none_supplied(): void
    {
        $this->fakeChain([['symbol' => 'X', 'option_type' => 'CE', 'strike_price' => 20500, 'ltp' => 120, 'oi' => 5000, 'volume' => 300]], []);

        $chain = $this->provider()->captureChain(['name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa']);

        $this->assertNull($chain);
    }

    public function test_returns_null_when_sidecar_call_fails(): void
    {
        Http::fake(['https://fyers-sidecar.test/optionchain*' => Http::response(['detail' => 'boom'], 502)]);

        $chain = $this->provider()->captureChain([
            'name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa',
            'expiry' => '2026-08-25',
        ]);

        $this->assertNull($chain);
    }

    public function test_returns_null_when_chain_has_no_option_legs(): void
    {
        // Index row only (e.g. a bad strikecount or a closed/expired symbol) — no legs to fold.
        $this->fakeChain([
            ['symbol' => 'NSE:FINNIFTY-INDEX', 'option_type' => '', 'ltp' => 20500, 'strike_price' => -1],
        ]);

        $chain = $this->provider()->captureChain([
            'name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa',
            'expiry' => '2026-08-25',
        ]);

        $this->assertNull($chain);
    }

    public function test_negative_oi_and_volume_clamp_to_zero(): void
    {
        // Same defensive rule as Kotak/SmartAPI folding — a single bad strike must degrade, not
        // crash the whole capture (a real Kotak incident, 2026-07-07).
        $this->fakeChain([
            ['symbol' => 'NSE:FINNIFTY-INDEX', 'option_type' => '', 'ltp' => 20500, 'strike_price' => -1],
            ['symbol' => 'NSE:FINNIFTY25AUG20500CE', 'option_type' => 'CE', 'strike_price' => 20500, 'ltp' => 120, 'oi' => -999, 'volume' => -5],
        ]);

        $chain = $this->provider()->captureChain([
            'name' => 'FINNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse_sa',
            'expiry' => '2026-08-25',
        ]);

        $row = $chain->rows[0];
        $this->assertSame(0, $row['ce_oi']);
        $this->assertSame(0, $row['ce_volume']);
    }
}
