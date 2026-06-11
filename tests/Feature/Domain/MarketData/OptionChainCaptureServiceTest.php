<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoSidecarClient;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Providers\KotakQuoteProvider;
use App\Domain\MarketData\Services\MarketSession;
use App\Domain\MarketData\Services\OptionChainCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OptionChainCaptureServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_captures_full_chain_with_raw_oi_and_atm(): void
    {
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
                    $token === 'F1'           => ['token' => 'F1', 'exchange' => 'mcx_fo', 'ltp' => 100, 'oi' => 500],
                    str_ends_with($token, '1') => ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 10, 'ltp' => 5, 'volume' => 3],
                    default                    => ['token' => $token, 'exchange' => 'mcx_fo', 'oi' => 20, 'ltp' => 7, 'volume' => 4],
                };
            }

            return Http::response(['quotes' => $rows], 200);
        }]);

        $service = new OptionChainCaptureService(
            new KotakQuoteProvider(new KotakNeoSidecarClient('http://sidecar.test', 'shhh', 5)),
            new MarketSession,
            new \App\Domain\MarketData\Services\DailyBaselineRecorder,
        );

        $result = $service->captureUnderlying(['name' => 'TESTC', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx']);

        $this->assertSame('ok', $result['status']);
        $this->assertSame(6, $result['legs']);
        $this->assertSame(3, $result['strikes']);

        $capture = OptionChainCapture::with('strikes')->firstOrFail();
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
}
