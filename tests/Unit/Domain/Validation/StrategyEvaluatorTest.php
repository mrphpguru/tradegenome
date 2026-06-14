<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Services\StrategyEvaluator;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class StrategyEvaluatorTest extends TestCase
{
    private function evaluator(): StrategyEvaluator
    {
        return new StrategyEvaluator(new RulesetParser, new IndicatorEngine, new ConditionEvaluator);
    }

    /** @param array<int, array{0:float,1:float,2:float,3:float}> $rows [open, high, low, close] */
    private function bars(array $rows): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 09:15:00');

        return array_map(function ($r) use (&$ts) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3], 1.0);
            $ts = $ts->addMinute();

            return $bar;
        }, $rows);
    }

    /** Build flat bars (o=h=l=c) from a close series. */
    private function closeBars(array $closes): array
    {
        return $this->bars(array_map(fn ($c) => [$c, $c, $c, $c], $closes));
    }

    private function report(array $ruleset, array $bars)
    {
        return $this->evaluator()->evaluate(
            'S', 'NIFTY', $ruleset, $bars, $bars[0]->ts, end($bars)->ts, 'm1',
        );
    }

    public function test_time_of_day_gates_entry_and_forces_a_square_off(): void
    {
        $mk = function (string $time, float $c) {
            return new Bar(CarbonImmutable::parse("2026-05-14 {$time}"), $c, $c, $c, $c, 1.0);
        };
        $bars = [
            $mk('09:25', 105),  // close>100 but before 9:30 — must NOT enter
            $mk('09:31', 105),  // after 9:30 — entry edge here
            $mk('09:32', 106),
            $mk('15:14', 107),  // before 15:15 — hold
            $mk('15:16', 108),  // >= 15:15 — hard square-off
        ];
        $ruleset = [
            'entry' => ['all' => [
                ['left' => 'close', 'op' => 'gt', 'right' => 100],
                ['left' => 'time', 'op' => 'gte', 'right' => 930],
            ]],
            'exit' => ['signal' => ['any' => [['left' => 'time', 'op' => 'gte', 'right' => 1515]]]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(1, $report->exitCount);
        $trade = $report->trades[0];
        $this->assertSame('09:31', $trade->entryAt->format('H:i'));   // not 09:25
        $this->assertSame('15:16', $trade->exitAt->format('H:i'));    // squared off after 15:15
        $this->assertSame(105.0, $trade->entryPrice);
    }

    public function test_signal_exit_closes_at_bar_close(): void
    {
        $bars = $this->closeBars([99, 101, 102, 98]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(1, $report->entryCount);
        $this->assertSame(1, $report->exitCount);
        $trade = $report->trades[0];
        $this->assertSame(ExitKind::Signal, $trade->exitReason);
        $this->assertEquals($bars[1]->ts, $trade->entryAt);
        $this->assertSame(101.0, $trade->entryPrice);
        $this->assertSame(98.0, $trade->exitPrice);
        $this->assertSame(2, $trade->barsHeld);
    }

    public function test_time_exit_after_n_bars(): void
    {
        $bars = $this->closeBars([99, 101, 101, 101, 101]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['time' => ['bars' => 2]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(1, $report->exitCount);
        $this->assertSame(ExitKind::Time, $report->trades[0]->exitReason);
        $this->assertSame(2, $report->trades[0]->barsHeld);
    }

    public function test_long_stop_fills_at_stop_level(): void
    {
        // enter at idx1 (close 101); idx2 low pierces 101-5=96.
        $bars = $this->bars([[99, 99, 99, 99], [101, 101, 101, 101], [100, 101, 95, 100]]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['stop' => ['points' => 5]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(ExitKind::Stop, $report->trades[0]->exitReason);
        $this->assertSame(96.0, $report->trades[0]->exitPrice);
    }

    public function test_long_target_fills_at_target_level(): void
    {
        $bars = $this->bars([[99, 99, 99, 99], [101, 101, 101, 101], [100, 107, 100, 105]]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['target' => ['points' => 5]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(ExitKind::Target, $report->trades[0]->exitReason);
        $this->assertSame(106.0, $report->trades[0]->exitPrice);
    }

    public function test_stop_takes_precedence_over_target_on_same_bar(): void
    {
        // idx2 pierces BOTH stop (96) and target (106); stop wins (conservative).
        $bars = $this->bars([[99, 99, 99, 99], [101, 101, 101, 101], [100, 107, 95, 100]]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['stop' => ['points' => 5], 'target' => ['points' => 5]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(ExitKind::Stop, $report->trades[0]->exitReason);
    }

    public function test_one_position_at_a_time_and_reentry_needs_fresh_edge(): void
    {
        $bars = $this->closeBars([99, 101, 102, 98, 103, 104]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars);

        // idx1 enter → idx3 exit (no second entry at idx2 while open); idx4 fresh edge re-enters, stays open.
        $this->assertSame(2, $report->entryCount);
        $this->assertSame(1, $report->exitCount);
        $this->assertTrue($report->hasOpenPosition());
        $this->assertEquals($bars[1]->ts, $report->trades[0]->entryAt); // first trade, not a re-fire at idx2
        $this->assertSame(2, $report->trades[0]->barsHeld);             // idx1 → idx3
    }

    public function test_no_exit_rules_leaves_position_open(): void
    {
        $bars = $this->closeBars([99, 101, 102]);
        $ruleset = ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(1, $report->entryCount);
        $this->assertSame(0, $report->exitCount);
        $this->assertTrue($report->hasOpenPosition());
        $this->assertSame(0.0, $report->avgHoldingBars);
    }

    public function test_holding_statistics(): void
    {
        $bars = $this->closeBars([99, 101, 98, 101, 102, 98]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['signal' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(2, $report->exitCount);     // holds of 1 and 2 bars
        $this->assertSame(1, $report->minHoldingBars);
        $this->assertSame(2, $report->maxHoldingBars);
        $this->assertSame(1.5, $report->avgHoldingBars);
    }

    public function test_consecutive_signal_exit_needs_the_full_streak(): void
    {
        // The canonical EMA Triple Trend exit shape: exit only after TWO consecutive closes < 100.
        $bars = $this->closeBars([99, 101, 102, 98, 99, 103]);
        $ruleset = [
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]],
            'exit' => ['any' => [['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 100]]]]],
        ];

        $report = $this->report($ruleset, $bars);

        // idx1 enter; idx3 (98) is a single close <100 → no exit; idx4 (99) completes the streak → exit.
        $this->assertSame(1, $report->exitCount);
        $this->assertSame(ExitKind::Signal, $report->trades[0]->exitReason);
        $this->assertEquals($bars[4]->ts, $report->trades[0]->exitAt);
        $this->assertSame(3, $report->trades[0]->barsHeld);
    }

    public function test_bear_stop_inverts(): void
    {
        // short entry when close < 100; bear stop fires when high rises to entry+5.
        $bars = $this->bars([[101, 101, 101, 101], [99, 99, 99, 99], [100, 105, 100, 102]]);
        $ruleset = [
            'direction' => 'bear',
            'entry' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 100]]],
            'exit' => ['stop' => ['points' => 5]],
        ];

        $report = $this->report($ruleset, $bars);

        $this->assertSame(Direction::Bear, $report->trades[0]->direction);
        $this->assertSame(ExitKind::Stop, $report->trades[0]->exitReason);
        $this->assertSame(104.0, $report->trades[0]->exitPrice); // 99 + 5
    }
}
