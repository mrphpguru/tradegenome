<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Services\IndexBreadthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IndexBreadthServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_counts_advances_declines_over_resolved_constituents(): void
    {
        // BANKNIFTY constituents from the repo file; create cash rows for a subset.
        foreach (['HDFCBANK' => 5.0, 'ICICIBANK' => 2.0, 'SBIN' => -3.0, 'AXISBANK' => 0.0] as $name => $change) {
            InstrumentMaster::create([
                'source' => 'kotak', 'exchange' => 'nse_cm',
                'instrument_token' => (string) crc32($name),
                'symbol' => "{$name}-EQ", 'name' => $name,
            ]);
        }

        Http::fake(['*/quotes' => function ($request) {
            $byChange = ['HDFCBANK' => 5.0, 'ICICIBANK' => 2.0, 'SBIN' => -3.0, 'AXISBANK' => 0.0];
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                foreach ($byChange as $name => $change) {
                    if ((string) crc32($name) === $token) {
                        $rows[] = ['token' => $token, 'exchange' => 'nse_cm', 'ltp' => 100, 'change' => $change];
                    }
                }
            }

            return Http::response(['quotes' => $rows], 200);
        }]);

        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));
        $breadth = (new IndexBreadthService($provider))->breadthFor('BANKNIFTY');

        $this->assertSame(2, $breadth->advances);   // HDFCBANK, ICICIBANK
        $this->assertSame(1, $breadth->declines);    // SBIN
        $this->assertSame(1, $breadth->unchanged);   // AXISBANK
        $this->assertSame(4, $breadth->quoted);
        $this->assertSame(12, $breadth->total);      // full BANKNIFTY membership
    }
}
