<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Services\InstrumentProfileRegistry;
use App\Domain\Trades\Enums\Market;
use Tests\TestCase;

class InstrumentProfileRegistryTest extends TestCase
{
    private InstrumentProfileRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new InstrumentProfileRegistry;
    }

    public function test_nifty_resolves_to_the_index_template(): void
    {
        $p = $this->registry->for('NIFTY');

        $this->assertSame('NIFTY', $p->symbol);
        $this->assertSame('index', $p->assetClass);
        $this->assertSame(Market::NSE, $p->market);
        $this->assertSame(1.5, $p->trendMoveAtr);
    }

    public function test_natural_gas_normalizes_spaces_and_resolves_to_the_commodity_template(): void
    {
        $p = $this->registry->for('Natural Gas');

        $this->assertSame('NATURALGAS', $p->symbol);
        $this->assertSame('commodity_fut', $p->assetClass);
        $this->assertSame(Market::MCX, $p->market);
        $this->assertSame(2.0, $p->trendMoveAtr); // commodities need a bigger move to call a trend
    }

    public function test_crude_oil_is_a_commodity(): void
    {
        $this->assertSame('commodity_fut', $this->registry->for('CRUDEOIL')->assetClass);
    }

    public function test_sensex_is_a_bse_index(): void
    {
        $p = $this->registry->for('SENSEX');

        $this->assertSame('index', $p->assetClass);
        $this->assertSame(Market::BSE, $p->market); // BSE index instrument, not NSE
    }

    public function test_unknown_symbol_degrades_to_the_index_template(): void
    {
        $p = $this->registry->for('SOMETHINGELSE');

        $this->assertSame('index', $p->assetClass);
        $this->assertFalse($this->registry->has('SOMETHINGELSE'));
    }

    public function test_has_recognises_known_symbols(): void
    {
        $this->assertTrue($this->registry->has('NIFTY'));
        $this->assertTrue($this->registry->has('Natural Gas'));
        $this->assertFalse($this->registry->has('FOO'));
    }
}
