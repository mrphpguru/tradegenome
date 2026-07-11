<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Model\AstMutation;
use App\Domain\StrategyCompiler\Model\PassExecutionTrace;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Model\PassResult;
use App\Domain\StrategyCompiler\Model\PassRunResult;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class PassFrameworkModelsTest extends TestCase
{
    public function test_pass_phase_order_is_pipeline_ordered(): void
    {
        $this->assertSame(0, PassPhase::Input->order());
        $this->assertSame(1, PassPhase::Intent->order());
        $this->assertSame(2, PassPhase::Validation->order());
        $this->assertSame(3, PassPhase::Lowering->order());

        // Ordering the enum by order() yields the canonical pipeline sequence.
        $phases = [PassPhase::Lowering, PassPhase::Input, PassPhase::Validation, PassPhase::Intent];
        usort($phases, static fn (PassPhase $a, PassPhase $b): int => $a->order() <=> $b->order());
        $this->assertSame(
            [PassPhase::Input, PassPhase::Intent, PassPhase::Validation, PassPhase::Lowering],
            $phases,
        );
    }

    public function test_ast_mutation(): void
    {
        $mutation = new AstMutation('annotate', 'rules[0]', 'tagged as entry');

        $this->assertSame('annotate', $mutation->type());
        $this->assertSame('rules[0]', $mutation->path());
        $this->assertSame('tagged as entry', $mutation->description());
        $this->assertSame(
            ['type' => 'annotate', 'path' => 'rules[0]', 'description' => 'tagged as entry'],
            $mutation->toArray(),
        );

        $this->assertNull((new AstMutation('insert', 'rules[1]'))->description());
    }

    public function test_pass_execution_trace(): void
    {
        $start = new DateTimeImmutable('2026-07-11T09:00:00.000000+00:00');
        $end = new DateTimeImmutable('2026-07-11T09:00:00.002500+00:00');

        $trace = new PassExecutionTrace('noop', PassPhase::Input, 0, $start, $end, 3, 1);

        $this->assertSame('noop', $trace->passName());
        $this->assertSame(PassPhase::Input, $trace->phase());
        $this->assertSame(0, $trace->priority());
        $this->assertSame(3, $trace->mutationCount());
        $this->assertSame(1, $trace->errorCount());
        $this->assertSame(2500, $trace->durationMicros());

        $arr = $trace->toArray();
        $this->assertSame('noop', $arr['pass_name']);
        $this->assertSame('input', $arr['phase']);
        $this->assertSame(0, $arr['priority']);
        $this->assertSame(2500, $arr['duration_micros']);
        $this->assertSame(3, $arr['mutation_count']);
        $this->assertSame(1, $arr['error_count']);
        $this->assertIsString(json_encode($arr));
    }

    public function test_pass_result(): void
    {
        $trace = $this->trace();
        $mutation = new AstMutation('annotate', 'n1');
        $result = new PassResult(true, [$mutation], $trace, []);

        $this->assertTrue($result->success());
        $this->assertSame([$mutation], $result->mutations());
        $this->assertSame($trace, $result->trace());
        $this->assertSame([], $result->errors());
        $this->assertFalse($result->hasErrors());

        $arr = $result->toArray();
        $this->assertTrue($arr['success']);
        $this->assertCount(1, $arr['mutations']);
        $this->assertSame('annotate', $arr['mutations'][0]['type']);
        $this->assertSame([], $arr['errors']);
    }

    public function test_pass_result_reports_errors(): void
    {
        $result = new PassResult(false, [], $this->trace(), ['boom']);

        $this->assertFalse($result->success());
        $this->assertTrue($result->hasErrors());
        $this->assertSame(['boom'], $result->errors());
    }

    public function test_pass_run_result_success_and_order(): void
    {
        $ok = new PassResult(true, [], $this->trace('a'), []);
        $ok2 = new PassResult(true, [], $this->trace('b'), []);
        $result = new PassRunResult([$ok, $ok2], halted: false);

        $this->assertSame(['a', 'b'], $result->orderedPassNames());
        $this->assertCount(2, $result->traces());
        $this->assertFalse($result->halted());
        $this->assertTrue($result->success());

        $arr = $result->toArray();
        $this->assertSame(['a', 'b'], $arr['ordered_pass_names']);
        $this->assertTrue($arr['success']);
        $this->assertFalse($arr['halted']);
    }

    public function test_pass_run_result_is_unsuccessful_when_halted(): void
    {
        $failed = new PassResult(false, [], $this->trace('a'), ['x']);
        $result = new PassRunResult([$failed], halted: true);

        $this->assertTrue($result->halted());
        $this->assertFalse($result->success());
    }

    public function test_pass_run_result_is_unsuccessful_when_any_pass_failed(): void
    {
        $ok = new PassResult(true, [], $this->trace('a'), []);
        $failed = new PassResult(false, [], $this->trace('b'), ['x']);
        // Not halted (halt disabled) but a pass still failed → not a success.
        $result = new PassRunResult([$ok, $failed], halted: false);

        $this->assertFalse($result->success());
    }

    private function trace(string $name = 'noop'): PassExecutionTrace
    {
        $now = new DateTimeImmutable;

        return new PassExecutionTrace($name, PassPhase::Input, 0, $now, $now, 0, 0);
    }
}
