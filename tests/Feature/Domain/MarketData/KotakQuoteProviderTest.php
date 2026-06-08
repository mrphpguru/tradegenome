<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KotakQuoteProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_maps_sidecar_quotes_back_to_instruments_by_exchange_and_token(): void
    {
        Http::fake([
            'http://sidecar.test/quotes' => Http::response(['quotes' => [[
                'token' => '2885', 'symbol' => 'RELIANCE-EQ', 'exchange' => 'nse_cm',
                'ltp' => 1291.0, 'change' => -12.7, 'pct_change' => -0.9742,
                'open' => 1304.5, 'high' => 1306.0, 'low' => 1288.0, 'close' => 1291.0,
                'volume' => 0.0, 'oi' => 0.0, 'updated_at' => 'Fri Jun 05 2026 05:30:00',
            ]]], 200),
        ]);

        $instrument = InstrumentMaster::create([
            'source' => 'kotak', 'exchange' => 'nse_cm', 'instrument_token' => '2885',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE',
        ]);

        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));
        $quotes = $provider->quotesFor(InstrumentMaster::all());

        $this->assertArrayHasKey($instrument->id, $quotes);
        $quote = $quotes[$instrument->id];
        $this->assertSame('RELIANCE-EQ', $quote->symbol);
        $this->assertSame(1291.0, $quote->ltp);
        $this->assertSame(-12.7, $quote->change);
        $this->assertSame(1306.0, $quote->high);

        Http::assertSent(fn ($request) => $request->hasHeader('X-Sidecar-Key', 'shhh')
            && $request['instruments'][0]['exchange_segment'] === 'nse_cm'
            && $request['instruments'][0]['instrument_token'] === '2885');
    }

    public function test_ignores_non_kotak_instruments(): void
    {
        Http::fake();

        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '2885', 'symbol' => 'RELIANCE-EQ',
        ]);

        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));

        $this->assertSame([], $provider->quotesFor(InstrumentMaster::all()));
        Http::assertNothingSent();
    }
}
