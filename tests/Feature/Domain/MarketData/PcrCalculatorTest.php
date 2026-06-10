<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Services\PcrCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PcrCalculatorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Strikes 100..200 step 10 (11 strikes); ref 150 → ATM index 5. Token encodes the
     * side (…1 = CE, …2 = PE) so the faked sidecar returns distinct OI: CE 100, PE 200.
     * ATM ratio = 200/100 = 2.0; the ±5 window sums 11 strikes (1100 CE, 2200 PE) → 2.0.
     */
    public function test_computes_atm_and_band_pcr_from_oi(): void
    {
        $expiry = now()->addDays(7)->toDateString();

        foreach (range(100, 200, 10) as $strike) {
            foreach (['CE' => 1, 'PE' => 2] as $type => $suffix) {
                InstrumentMaster::create([
                    'source' => 'kotak', 'exchange' => 'nse_fo',
                    'instrument_token' => (string) ($strike * 10 + $suffix),
                    'symbol' => "TESTIDX{$strike}{$type}", 'name' => 'TESTIDX',
                    'instrument_type' => 'OPTIDX', 'option_type' => $type,
                    'strike_price' => $strike, 'expiry_date' => $expiry,
                ]);
            }
        }

        Http::fake(['*/quotes' => function ($request) {
            $rows = [];
            foreach ($request['instruments'] as $i) {
                $token = (string) $i['instrument_token'];
                $isCe = str_ends_with($token, '1');
                $rows[] = ['token' => $token, 'exchange' => 'nse_fo', 'oi' => $isCe ? 100 : 200];
            }

            return Http::response(['quotes' => $rows], 200);
        }]);

        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));
        $bands = (new PcrCalculator($provider))->bandsFor('TESTIDX', 'nse_fo', 150.0);

        $this->assertSame(150.0, $bands->atmStrike);
        $this->assertSame($expiry, $bands->expiry);
        $this->assertSame(2.0, $bands->pcrAtm);
        $this->assertSame(2.0, $bands->pcrBand);
        $this->assertSame(2200.0, $bands->bandPeOi);   // 11 strikes × 200
        $this->assertSame(1100.0, $bands->bandCeOi);   // 11 strikes × 100
        $this->assertSame(11, $bands->strikeCount);
    }

    public function test_empty_when_no_options_for_underlying(): void
    {
        Http::fake();

        $provider = new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5));
        $bands = (new PcrCalculator($provider))->bandsFor('NOPE', 'nse_fo', 150.0);

        $this->assertFalse($bands->hasData());
        Http::assertNothingSent();
    }
}
