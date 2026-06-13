<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\ValueObjects\CallSpec;
use App\Domain\Validation\ValueObjects\TradeResult;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ValueObjectsTest extends TestCase
{
    public function test_call_spec_stop_drives_the_metric_basis(): void
    {
        $base = ['NIFTY', Direction::Bull, CarbonImmutable::parse('2026-06-12 09:30'), '5m'];

        $this->assertTrue((new CallSpec(...$base, stop: 24800.0))->hasStop());
        $this->assertFalse((new CallSpec(...$base))->hasStop());
    }

    public function test_trade_result_holds_both_bases(): void
    {
        $result = new TradeResult(
            direction: Direction::Bull,
            outcome: Outcome::Correct,
            regime: Regime::TrendingUp,
            rMultiple: 1.5,
            pct: 0.8,
            holdingBars: 6,
        );

        $this->assertSame(1.5, $result->rMultiple);
        $this->assertSame(0.8, $result->pct);
        $this->assertTrue($result->outcome->scored());
    }
}
