<?php

namespace Tests\Unit\Domain\Validation\Process;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use App\Domain\Validation\Process\Exceptions\ProcessNotYetCompilableException;
use App\Domain\Validation\Process\ProcessCompiler;
use App\Domain\Validation\Services\StrategyEvaluator;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Phase 1 foundation: a StrategyProcess compiles to the existing DSL exactly, and backtests
 * identically to a hand-written ruleset (proving "1-state machine = today's engine"). Sequential
 * constructs are rejected explicitly until the Phase-2 evaluator.
 */
class ProcessCompilerTest extends TestCase
{
    private function compiler(): ProcessCompiler
    {
        return new ProcessCompiler;
    }

    private function evaluator(): StrategyEvaluator
    {
        return new StrategyEvaluator(new RulesetParser, new IndicatorEngine, new ConditionEvaluator);
    }

    /** A systematic strategy: enter when close > ema2, exit when close < ema2. */
    private function systematicProcess(): StrategyProcess
    {
        return new StrategyProcess(
            direction: Direction::Bull,
            instrument: 'NIFTY',
            timeframe: 'm1',
            indicators: [['name' => 'ema2', 'fn' => 'ema', 'input' => 'close', 'period' => 2]],
            steps: [
                ProcessStep::enterWhen(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]]),
                ProcessStep::exit(condition: ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]),
            ],
        );
    }

    /** @param float[] $closes */
    private function bars(array $closes): array
    {
        $ts = CarbonImmutable::parse('2026-06-10 09:15:00');

        return array_map(function ($c) use (&$ts) {
            $bar = new Bar($ts, $c, $c, $c, $c, 1.0);
            $ts = $ts->addMinute();

            return $bar;
        }, $closes);
    }

    public function test_compiles_a_systematic_process_to_the_exact_ruleset(): void
    {
        $expected = [
            'direction' => 'bull',
            'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
            'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
        ];

        $this->assertEquals($expected, $this->compiler()->compile($this->systematicProcess()));
    }

    public function test_compiled_ruleset_backtests_identically_to_a_hand_written_one(): void
    {
        $bars = $this->bars([10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 15, 30, 31, 20, 19]); // ema2 used from idx9 (library warm-up)

        // Hand-written exactly as a developer would author it today.
        $handWritten = [
            'direction' => 'bull',
            'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
            'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
        ];
        $compiled = $this->compiler()->compile($this->systematicProcess());

        $fromTo = [$bars[0]->ts, end($bars)->ts, 'm1'];
        $hand = $this->evaluator()->evaluate('S', 'NIFTY', $handWritten, $bars, ...$fromTo);
        $proc = $this->evaluator()->evaluate('S', 'NIFTY', $compiled, $bars, ...$fromTo);

        $this->assertGreaterThanOrEqual(1, count($hand->trades)); // the fixture actually trades
        $this->assertSame(count($hand->trades), count($proc->trades));
        $this->assertSame(
            array_map(fn ($t) => [$t->entryAt->toIso8601String(), $t->exitAt->toIso8601String()], $hand->trades),
            array_map(fn ($t) => [$t->entryAt->toIso8601String(), $t->exitAt->toIso8601String()], $proc->trades),
        );
    }

    public function test_rejects_sequential_steps_until_phase_2(): void
    {
        $sequential = new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            indicators: [['name' => 'ema5', 'fn' => 'ema', 'input' => 'close', 'period' => 5]],
            steps: [
                new ProcessStep(StepKind::WaitFor, condition: ['all' => [['left' => 'low', 'op' => 'gt', 'right' => 'ema5']]]),
                new ProcessStep(StepKind::Mark, anchor: 'rejection'),
                ProcessStep::enterWhen(['all' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema5']]]),
            ],
        );

        $this->expectException(ProcessNotYetCompilableException::class);
        $this->compiler()->compile($sequential);
    }

    public function test_requires_exactly_one_entry_trigger(): void
    {
        $noTrigger = new StrategyProcess(Direction::Bull, 'NIFTY', 'm1', steps: [
            ProcessStep::exit(condition: ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]),
        ]);

        $this->expectException(ProcessNotYetCompilableException::class);
        $this->compiler()->compile($noTrigger);
    }
}
