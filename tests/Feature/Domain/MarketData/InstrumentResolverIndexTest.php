<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\InstrumentResolver;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Index symbols (NIFTY, BANKNIFTY) must resolve to their charting AMXIDX index
 * instrument — NOT the bare-symbol placeholder row that returns no candles.
 */
class InstrumentResolverIndexTest extends TestCase
{
    use RefreshDatabase;

    private function master(array $attrs): void
    {
        InstrumentMaster::create(array_merge([
            'source' => 'smartapi', 'exchange' => 'NSE', 'is_active' => true,
        ], $attrs));
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Real scrip-master shape: a non-charting bare-symbol row AND the AMXIDX index row.
        $this->master(['instrument_token' => '26000', 'symbol' => 'NIFTY', 'name' => 'NIFTY', 'instrument_type' => null]);
        $this->master(['instrument_token' => '99926000', 'symbol' => 'Nifty 50', 'name' => 'NIFTY', 'instrument_type' => 'AMXIDX']);

        $this->master(['instrument_token' => '26009', 'symbol' => 'BANKNIFTY', 'name' => 'BANKNIFTY', 'instrument_type' => null]);
        $this->master(['instrument_token' => '99926009', 'symbol' => 'Nifty Bank', 'name' => 'BANKNIFTY', 'instrument_type' => 'AMXIDX']);

        // An equity has no AMXIDX row.
        $this->master(['instrument_token' => '2885', 'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ']);
    }

    private function resolve(string $symbol): ?InstrumentMaster
    {
        return app(InstrumentResolver::class)->resolveInstrument($symbol, Market::NSE, CarbonImmutable::now(), 'smartapi');
    }

    public function test_nifty_resolves_to_the_index_candle_token(): void
    {
        $this->assertSame('99926000', $this->resolve('NIFTY')?->instrument_token);
    }

    public function test_banknifty_resolves_to_the_index_candle_token(): void
    {
        $this->assertSame('99926009', $this->resolve('BANKNIFTY')?->instrument_token);
    }

    public function test_equity_is_unchanged_and_does_not_match_an_index(): void
    {
        $this->assertSame('2885', $this->resolve('RELIANCE-EQ')?->instrument_token);
    }

    public function test_unknown_symbol_still_returns_null(): void
    {
        $this->assertNull($this->resolve('DOESNOTEXIST'));
    }
}
