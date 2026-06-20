<?php

namespace Tests\Feature\Domain\MarketData;

use Tests\Support\MarketData\CandleSeriesFactory;
use Tests\Support\MarketData\EngineTestHelpers;
use Tests\TestCase;

/**
 * Instrument-agnosticism guard: the same shape at ×100 the price (with the same
 * profile) must yield an identical state, direction and score. If a raw point or
 * price leaks into a detector, this fails.
 */
class MarketStateAgnosticismTest extends TestCase
{
    use EngineTestHelpers;

    public static function shapes(): array
    {
        return [
            'uptrend' => ['uptrend', 30],
            'range' => ['range', 32],
            'squeeze' => ['squeeze', 40],
            'burst' => ['burst', 40],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shapes')]
    public function test_classification_is_invariant_to_price_scale(string $shape, int $bars): void
    {
        $small = CandleSeriesFactory::$shape($bars, 100, 1);
        $large = CandleSeriesFactory::$shape($bars, 10000, 100);

        $a = $this->classify($small);
        $b = $this->classify($large);

        $this->assertSame($a->primary->state, $b->primary->state);
        $this->assertSame($a->primary->direction, $b->primary->direction);
        // Confidence is identical to float tolerance; displayScore can only differ by a
        // rounding boundary, never materially (a real point/price leak moves it far more).
        $this->assertEqualsWithDelta($a->primary->confidence, $b->primary->confidence, 1e-9);
        $this->assertEqualsWithDelta($a->primary->displayScore, $b->primary->displayScore, 0.1);
    }
}
