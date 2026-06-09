<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Providers\TwelveDataQuoteProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TwelveDataQuoteProviderTest extends TestCase
{
    public function test_maps_batched_quotes_keyed_by_symbol(): void
    {
        config(['services.twelvedata.key' => 'testkey', 'services.twelvedata.base_url' => 'https://td.test']);

        Http::fake(['https://td.test/quote*' => Http::response([
            'DXY' => [
                'symbol' => 'DXY', 'open' => '99.20', 'high' => '99.60', 'low' => '99.10',
                'close' => '99.50', 'previous_close' => '99.25', 'change' => '0.25', 'percent_change' => '0.25',
                'datetime' => '2026-06-10',
            ],
            'USD/INR' => [
                'symbol' => 'USD/INR', 'open' => '85.10', 'high' => '85.50', 'low' => '85.00',
                'close' => '85.40', 'previous_close' => '85.20', 'change' => '0.20', 'percent_change' => '0.235',
                'datetime' => '2026-06-10',
            ],
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['DXY', 'USD/INR']);

        $this->assertArrayHasKey('DXY', $quotes);
        $this->assertArrayHasKey('USD/INR', $quotes);
        $this->assertSame(99.50, $quotes['DXY']->ltp);
        $this->assertSame(0.25, $quotes['DXY']->change);
        $this->assertSame(85.40, $quotes['USD/INR']->ltp);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'symbol=DXY%2CUSD%2FINR')
            && str_contains($r->url(), 'apikey=testkey'));
    }

    public function test_unwraps_single_symbol_response_shape(): void
    {
        config(['services.twelvedata.key' => 'testkey', 'services.twelvedata.base_url' => 'https://td.test']);

        Http::fake(['https://td.test/quote*' => Http::response([
            'symbol' => 'DXY', 'close' => '99.50', 'change' => '0.25', 'percent_change' => '0.25',
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['DXY']);

        $this->assertSame(99.50, $quotes['DXY']->ltp);
    }

    public function test_returns_empty_without_a_key_and_makes_no_call(): void
    {
        config(['services.twelvedata.key' => null]);
        Http::fake();

        $this->assertSame([], (new TwelveDataQuoteProvider)->quotes(['DXY', 'USD/INR']));
        Http::assertNothingSent();
    }

    public function test_skips_error_rows(): void
    {
        config(['services.twelvedata.key' => 'testkey', 'services.twelvedata.base_url' => 'https://td.test']);

        Http::fake(['https://td.test/quote*' => Http::response([
            'DXY'     => ['symbol' => 'DXY', 'close' => '99.50'],
            'USD/INR' => ['status' => 'error', 'message' => 'symbol not found'],
        ], 200)]);

        $quotes = (new TwelveDataQuoteProvider)->quotes(['DXY', 'USD/INR']);

        $this->assertArrayHasKey('DXY', $quotes);
        $this->assertArrayNotHasKey('USD/INR', $quotes);
    }
}
