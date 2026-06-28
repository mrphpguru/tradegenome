<?php

namespace Tests\Unit\Domain\Validation\Process;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\SequenceEvaluator;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Phase 2: the sequential state-machine evaluator. Proves a real discretionary setup —
 * extend → mark a rejection candle → confirm with a red break below it → short, with a
 * structural stop and a 1:R target — backtests deterministically into TradeEvents.
 */
class SequenceEvaluatorTest extends TestCase
{
    private function evaluator(): SequenceEvaluator
    {
        return new SequenceEvaluator(new RulesetParser, new IndicatorEngine, new ConditionEvaluator);
    }

    /** @param array<int,array{0:float,1:float,2:float,3:float}> $rows [open, high, low, close] */
    private function bars(array $rows): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 09:15:00');

        return array_map(function ($r) use (&$ts) {
            $bar = new Bar($ts, $r[0], $r[1], $r[2], $r[3], 1.0);
            $ts = $ts->addMinutes(5);

            return $bar;
        }, $rows);
    }

    /** Extend above 100 → mark a spike-high candle «rej» → red candle closing below «rej».low → short. */
    private function rejectionShort(): StrategyProcess
    {
        return new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
                ProcessStep::mark('rej', ['all' => [['left' => 'high', 'op' => 'gt', 'right' => 105]]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],     // red candle
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],  // breaks the rejection low
                ]]),
                ProcessStep::exit(risk: [
                    'stop' => ['anchor' => 'previous', 'field' => 'high'],    // structural
                    'target' => ['r_multiple' => 3],                          // 1 : 3
                ]),
            ],
        );
    }

    /** The rejection short, plus an invalidation condition that resets a half-built setup. */
    private function rejectionShortWithReset(array $reset): StrategyProcess
    {
        return new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
                ProcessStep::mark('rej', ['all' => [['left' => 'high', 'op' => 'gt', 'right' => 105]]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
                ]]),
                ProcessStep::exit(risk: [
                    'stop' => ['anchor' => 'previous', 'field' => 'high'],
                    'target' => ['r_multiple' => 3],
                ]),
            ],
            reset: $reset,
        );
    }

    public function test_entry_trigger_has_priority_over_an_overlapping_invalidation(): void
    {
        // reset = "low < 102" is ALSO true on the entry bar (low 100). The entry must still win —
        // an invalidation that overlaps the entry geometry must not cancel the trade.
        $bars = $this->bars([
            [100, 100, 100, 100],   // 0 nothing
            [106, 106, 106, 106],   // 1 close>100 → WaitFor advances (low 106, no reset)
            [104, 108, 104, 106],   // 2 high>105 → MARK «rej» (low 104, no reset)
            [106, 106, 100, 101],   // 3 red AND close 101 < «rej».low 104 → ENTER; low 100 < 102 but trigger wins
            [100, 102, 78, 82],     // 4 target 101 − 3×7 = 80
        ]);

        $report = $this->evaluator()->evaluate(
            $this->rejectionShortWithReset(['all' => [['left' => 'low', 'op' => 'lt', 'right' => 102]]]),
            $bars, $bars[0]->ts, end($bars)->ts,
        );

        $this->assertCount(1, $report->trades);
        $this->assertSame($bars[3]->ts->toIso8601String(), $report->trades[0]->entryAt->toIso8601String());
        $this->assertSame(ExitKind::Target, $report->trades[0]->exitReason);
    }

    public function test_invalidation_tears_down_a_half_built_setup_before_the_trigger(): void
    {
        // After «rej» is marked, a NON-triggering bar breaches the reset level → the setup is
        // discarded (anchor gone, pointer back to WaitFor), so the later red break-below is no trade.
        $bars = $this->bars([
            [100, 100, 100, 100],   // 0
            [106, 106, 106, 106],   // 1 WaitFor advances
            [104, 108, 104, 106],   // 2 MARK «rej» (low 104)
            [105, 107, 98, 107],    // 3 green (not a trigger) AND low 98 < 102 → INVALIDATE, setup torn down
            [106, 106, 90, 91],     // 4 red & close 91 < 104, but «rej» is gone and WaitFor (close>100) fails at 91
        ]);

        $report = $this->evaluator()->evaluate(
            $this->rejectionShortWithReset(['all' => [['left' => 'low', 'op' => 'lt', 'right' => 102]]]),
            $bars, $bars[0]->ts, end($bars)->ts,
        );

        $this->assertCount(0, $report->trades);
    }

    public function test_candle_geometry_primitives_gate_a_wick_rejection_mark(): void
    {
        // The Mark now requires a WICK-REJECTION candle — a long upper wick relative to the body
        // (upper_wick > body) — geometry the engine could not express before the candle primitives.
        $process = new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
                ProcessStep::mark('rej', ['all' => [['left' => 'upper_wick', 'op' => 'gt', 'right' => 'body']]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 3]]),
            ],
        );

        // Bar 2 is a long-upper-wick candle (wick 5 > body 1) → it qualifies as «rej» → entry fires.
        $withWick = $this->bars([
            [100, 100, 100, 100],   // 0
            [101, 101, 101, 101],   // 1 close>100 → WaitFor advances
            [104, 110, 103, 105],   // 2 upper_wick 110−105=5 > body 1 → MARK «rej» (low 103)
            [105, 105, 98, 99],     // 3 red AND close 99 < «rej».low 103 → ENTER
        ]);
        $this->assertSame(1, $this->evaluator()->evaluate($process, $withWick, $withWick[0]->ts, end($withWick)->ts)->entryCount);

        // Same shape but the index-2 candle has almost no upper wick (0.2 < body 1) → never marked → no entry.
        $noWick = $this->bars([
            [100, 100, 100, 100],
            [101, 101, 101, 101],
            [104, 105.2, 103, 105], // upper_wick 0.2 < body 1 → no MARK
            [105, 105, 98, 99],
        ]);
        $this->assertSame(0, $this->evaluator()->evaluate($process, $noWick, $noWick[0]->ts, end($noWick)->ts)->entryCount);
    }

    public function test_glossary_term_expands_to_candle_geometry_conditions(): void
    {
        // «rejection» is a DEFINED TERM — a top-heavy wick candle (≥50% upper wick, ≤30% body).
        // The Mark step references it as {term:'rejection'}; the evaluator lowers it to the
        // candle-geometry comparisons before running. No primitives are spelled out in the step.
        $glossary = ['rejection' => ['all' => [
            ['left' => 'upper_wick_pct', 'op' => 'gte', 'right' => 0.5],
            ['left' => 'body_pct', 'op' => 'lte', 'right' => 0.3],
        ]]];
        $steps = [
            ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
            ProcessStep::mark('rej', ['all' => [['term' => 'rejection']]]),
            ProcessStep::enterWhen(['all' => [
                ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
            ]]),
            ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 3]]),
        ];

        $bars = $this->bars([
            [100, 100, 100, 100],   // 0
            [101, 101, 101, 101],   // 1 close>100 → WaitFor advances
            [104, 110, 103, 105],   // 2 upper_wick_pct .71 ≥ .5, body_pct .14 ≤ .3 → «rejection» → MARK (low 103)
            [105, 105, 98, 99],     // 3 red AND close 99 < «rej».low 103 → ENTER
        ]);

        $defined = new StrategyProcess(direction: Direction::Bear, instrument: 'NIFTY', timeframe: 'm5', steps: $steps, glossary: $glossary);
        $this->assertSame(1, $this->evaluator()->evaluate($defined, $bars, $bars[0]->ts, end($bars)->ts)->entryCount);

        // An UNKNOWN term lowers to an empty ANY group (never true) — a typo can't silently fire a trade.
        $undefined = new StrategyProcess(direction: Direction::Bear, instrument: 'NIFTY', timeframe: 'm5', steps: $steps, glossary: []);
        $this->assertSame(0, $this->evaluator()->evaluate($undefined, $bars, $bars[0]->ts, end($bars)->ts)->entryCount);
    }

    public function test_sequential_setup_enters_short_and_hits_the_r_multiple_target(): void
    {
        $bars = $this->bars([
            [100, 100, 100, 100],   // 0 nothing
            [101, 101, 101, 101],   // 1 close>100 → WaitFor advances
            [104, 108, 104, 106],   // 2 high>105 → MARK «rej» (low 104, high 108)
            [106, 106, 100, 101],   // 3 red AND close 101 < «rej».low 104 → ENTER SHORT @101; «previous»=bar2 (high 108)
            [100, 102, 78, 82],     // 4 stop 108 not hit; target 101-3×7=80, low 78 ≤ 80 → TARGET @80
        ]);

        $report = $this->evaluator()->evaluate($this->rejectionShort(), $bars, $bars[0]->ts, end($bars)->ts);

        $this->assertCount(1, $report->trades);
        $t = $report->trades[0];
        $this->assertSame(Direction::Bear, $t->direction);
        $this->assertSame($bars[3]->ts->toIso8601String(), $t->entryAt->toIso8601String());
        $this->assertSame(101.0, $t->entryPrice);
        $this->assertSame(80.0, $t->exitPrice);                 // entry 101 − 3 × risk(7)
        $this->assertSame(ExitKind::Target, $t->exitReason);
        $this->assertSame(1, $t->barsHeld);
    }

    public function test_structural_stop_fires_when_price_runs_back_up(): void
    {
        $bars = $this->bars([
            [100, 100, 100, 100],
            [101, 101, 101, 101],
            [104, 108, 104, 106],   // «rej»/«previous» high = 108
            [106, 106, 100, 101],   // ENTER SHORT @101, stop = 108
            [102, 110, 101, 109],   // high 110 ≥ 108 → STOP @108
        ]);

        $t = $this->evaluator()->evaluate($this->rejectionShort(), $bars, $bars[0]->ts, end($bars)->ts)->trades[0];

        $this->assertSame(ExitKind::Stop, $t->exitReason);
        $this->assertSame(108.0, $t->exitPrice);
    }

    public function test_no_trade_when_the_sequence_never_completes(): void
    {
        // Extends and marks, but no red candle ever closes below the rejection low.
        $bars = $this->bars([
            [100, 100, 100, 100],
            [101, 101, 101, 101],
            [104, 108, 104, 106],
            [106, 110, 105, 109],   // green, stays high — trigger never met
            [109, 112, 108, 111],
        ]);

        $report = $this->evaluator()->evaluate($this->rejectionShort(), $bars, $bars[0]->ts, end($bars)->ts);

        $this->assertCount(0, $report->trades);
    }
}
