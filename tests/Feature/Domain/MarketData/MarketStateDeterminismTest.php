<?php

namespace Tests\Feature\Domain\MarketData;

use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\EngineTestHelpers;
use Tests\TestCase;

/** Same inputs ⇒ same result. The engine reads no clock beyond the supplied asOf. */
class MarketStateDeterminismTest extends TestCase
{
    use EngineTestHelpers;

    public function test_repeated_classification_is_identical(): void
    {
        $candles = CandleSeriesFactory::uptrend(30);

        $a = $this->classify($candles);
        $b = $this->classify($candles);

        $this->assertSame($a->primary->state, $b->primary->state);
        $this->assertSame($a->primary->direction, $b->primary->direction);
        $this->assertSame($a->primary->confidence, $b->primary->confidence);
        $this->assertSame($a->primary->displayScore, $b->primary->displayScore);
        $this->assertSame(
            array_map(fn ($e) => $e->label, $a->primary->evidence),
            array_map(fn ($e) => $e->label, $b->primary->evidence),
        );
    }
}
