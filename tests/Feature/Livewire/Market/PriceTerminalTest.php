<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Livewire\Market\PriceTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PriceTerminalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('brokerfeed.smartapi', [
            'base'               => 'https://smartapi.test',
            'api_key'            => 'FEEDKEY',
            'historical_api_key' => 'HISTKEY',
            'client_code'        => 'TESTCODE',
            'mpin'               => '1234',
            'totp_secret'        => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
        ]);

        Http::fake([
            '*loginByPassword' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => ['jwtToken' => 'JWT', 'refreshToken' => 'REF', 'feedToken' => 'FEED'],
            ], 200),
            '*getCandleData*' => Http::response([
                'status' => true, 'message' => 'SUCCESS', 'errorcode' => '',
                'data' => [
                    ['2026-06-09T00:00:00+05:30', 100, 112, 98, 105, 1000],
                    ['2026-06-10T00:00:00+05:30', 105, 120, 104, 118, 1500],
                ],
            ], 200),
        ]);

        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NSE', 'instrument_token' => '2885',
            'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ', 'is_active' => true,
        ]);
    }

    public function test_mount_selects_a_default_and_loads_candles(): void
    {
        $t = Livewire::test(PriceTerminal::class);

        $this->assertNotNull($t->get('instrumentId'));
        $this->assertSame('RELIANCE-EQ', $t->get('meta')['symbol']);
        $this->assertSame(118.0, $t->get('meta')['last']);   // last close
        $this->assertCount(2, $t->get('series'));
        $this->assertSame(105.0, $t->get('series')[0]['close']);
        $this->assertSame(118.0, $t->get('series')[1]['close']);
        $t->assertDispatched('chart-data');
    }

    public function test_search_returns_smartapi_instruments(): void
    {
        Livewire::test(PriceTerminal::class)
            ->set('query', 'RELIA')
            ->assertSee('RELIANCE-EQ');
    }

    public function test_changing_timeframe_reloads_and_redispatches(): void
    {
        Livewire::test(PriceTerminal::class)
            ->call('setTimeframe', 'm15')
            ->assertSet('timeframe', 'm15')
            ->assertDispatched('chart-data');
    }

    public function test_invalid_timeframe_is_ignored(): void
    {
        Livewire::test(PriceTerminal::class)
            ->call('setTimeframe', 'bogus')
            ->assertSet('timeframe', 'd1');
    }
}
