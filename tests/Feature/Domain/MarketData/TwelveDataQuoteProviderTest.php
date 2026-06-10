<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Providers\TwelveDataQuoteProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TwelveDataQuoteProviderTest extends TestCase
{
    private function configureKey(): void
    {
        config(['services.twelvedata.key' => 'testkey', 'services.twelvedata.base_url' => 'https://td.test']);
    }

    public function test_returns_direct_quote_for_usd_inr(): void
    {
        $this->configureKey();
        Http::fake(['https://td.test/quote*' => Http::response([
            'symbol' => 'USD/INR', 'open' => '95.10', 'high' => '95.50', 'low' => '95.00',
            'close' => '95.40', 'previous_close' => '95.20', 'change' => '0.20', 'percent_change' => '0.21',
            'datetime' => '2026-06-10',
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['USD/INR']);

        $this->assertArrayHasKey('USD/INR', $quotes);
        $this->assertSame(95.40, $quotes['USD/INR']->ltp);
        $this->assertSame(0.20, $quotes['USD/INR']->change);
    }

    public function test_synthesizes_dxy_from_component_pairs(): void
    {
        $this->configureKey();
        // Live component values that compute to DXY ≈ 99.878 (prev ≈ 99.95).
        Http::fake(['https://td.test/quote*' => Http::response([
            'EUR/USD' => ['symbol' => 'EUR/USD', 'close' => '1.15563', 'previous_close' => '1.15442'],
            'USD/JPY' => ['symbol' => 'USD/JPY', 'close' => '160.47958', 'previous_close' => '160.3675'],
            'GBP/USD' => ['symbol' => 'GBP/USD', 'close' => '1.33928', 'previous_close' => '1.33789'],
            'USD/CAD' => ['symbol' => 'USD/CAD', 'close' => '1.39285', 'previous_close' => '1.39497'],
            'USD/SEK' => ['symbol' => 'USD/SEK', 'close' => '9.48238', 'previous_close' => '9.47021'],
            'USD/CHF' => ['symbol' => 'USD/CHF', 'close' => '0.79812', 'previous_close' => '0.79827'],
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['DXY']);

        $this->assertArrayHasKey('DXY', $quotes);
        $this->assertEqualsWithDelta(99.878, $quotes['DXY']->ltp, 0.01);
        $this->assertEqualsWithDelta(-0.072, $quotes['DXY']->change, 0.01);

        // One batch call carrying the six component symbols, not "DXY".
        Http::assertSent(fn ($r) => str_contains($r->url(), 'EUR%2FUSD')
            && str_contains($r->url(), 'USD%2FCHF')
            && ! str_contains($r->url(), 'symbol=DXY'));
    }

    public function test_dxy_omitted_when_a_component_is_missing(): void
    {
        $this->configureKey();
        Http::fake(['https://td.test/quote*' => Http::response([
            'EUR/USD' => ['symbol' => 'EUR/USD', 'close' => '1.15'],
            'USD/JPY' => ['status' => 'error', 'message' => 'not found'],
            'USD/INR' => ['symbol' => 'USD/INR', 'close' => '95.40'],
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['DXY', 'USD/INR']);

        $this->assertArrayNotHasKey('DXY', $quotes);   // incomplete basket → no synthetic value
        $this->assertArrayHasKey('USD/INR', $quotes);  // unrelated symbol still resolves
    }

    public function test_returns_empty_without_a_key_and_makes_no_call(): void
    {
        config(['services.twelvedata.key' => null]);
        Http::fake();

        $this->assertSame([], (new TwelveDataQuoteProvider)->quotes(['DXY', 'USD/INR']));
        Http::assertNothingSent();
    }
}
