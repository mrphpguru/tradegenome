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

    public function test_commodity_resolves_to_the_nearest_non_expired_future(): void
    {
        // A non-charting COMDTY spot + three futures (one expired, two live).
        $this->master(['exchange' => 'MCX', 'instrument_token' => '401', 'symbol' => 'NATURALGASCOM', 'name' => 'NATURALGAS', 'instrument_type' => 'COMDTY']);
        $this->master(['exchange' => 'MCX', 'instrument_token' => 'EXPIRED', 'symbol' => 'NATURALGAS25MAY26FUT', 'name' => 'NATURALGAS', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-05-25']);
        $this->master(['exchange' => 'MCX', 'instrument_token' => 'FRONT', 'symbol' => 'NATURALGAS25JUN26FUT', 'name' => 'NATURALGAS', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-06-25']);
        $this->master(['exchange' => 'MCX', 'instrument_token' => 'NEXT', 'symbol' => 'NATURALGAS28JUL26FUT', 'name' => 'NATURALGAS', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-07-28']);

        $row = app(InstrumentResolver::class)->resolveInstrument(
            'NATURALGAS', Market::MCX, CarbonImmutable::parse('2026-06-19'), 'smartapi',
        );

        $this->assertSame('FRONT', $row?->instrument_token); // nearest non-expired, not the spot or the expired/back month
    }

    public function test_bse_index_resolves_under_the_bse_exchange(): void
    {
        $this->master(['exchange' => 'BSE', 'instrument_token' => '99919000', 'symbol' => 'SENSEX', 'name' => 'SENSEX', 'instrument_type' => 'AMXIDX']);

        $resolver = app(InstrumentResolver::class);
        $now = CarbonImmutable::now();

        $this->assertSame('99919000', $resolver->resolveInstrument('SENSEX', Market::BSE, $now, 'smartapi')?->instrument_token);
        $this->assertNull($resolver->resolveInstrument('SENSEX', Market::NSE, $now, 'smartapi')); // wrong exchange → miss
    }

    public function test_commodity_skips_a_fully_expired_curve(): void
    {
        $this->master(['exchange' => 'MCX', 'instrument_token' => 'OLD', 'symbol' => 'CRUDEOIL18JUN26FUT', 'name' => 'CRUDEOIL', 'instrument_type' => 'FUTCOM', 'expiry_date' => '2026-06-18']);

        $row = app(InstrumentResolver::class)->resolveInstrument(
            'CRUDEOIL', Market::MCX, CarbonImmutable::parse('2026-06-19'), 'smartapi',
        );

        $this->assertNull($row); // the only contract expired before the reference
    }
}
