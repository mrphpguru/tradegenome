<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Enums\Operator;
use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\ValueObjects\CallSpec;
use App\Domain\Validation\ValueObjects\Condition;
use App\Domain\Validation\ValueObjects\ExitRule;
use App\Domain\Validation\ValueObjects\RiskModel;
use App\Domain\Validation\ValueObjects\Ruleset;
use App\Domain\Validation\ValueObjects\TradeResult;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ValueObjectsTest extends TestCase
{
    public function test_ruleset_reports_whether_it_has_a_stop(): void
    {
        $entry = new Condition('rsi', Operator::LessThan, 30.0);

        $withStop = new Ruleset(
            entries: [$entry],
            exits: [new ExitRule(ExitKind::Target, 2.0), new ExitRule(ExitKind::Stop, 1.0)],
            risk: new RiskModel(sizeR: 1.0, rr: 2.0),
        );
        $withoutStop = new Ruleset(
            entries: [$entry],
            exits: [new ExitRule(ExitKind::Time, 10.0)],
            risk: new RiskModel,
        );

        $this->assertTrue($withStop->hasStop());   // → R-multiple basis
        $this->assertFalse($withoutStop->hasStop()); // → percent basis
    }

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
