<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Compiler\PassRunner;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassRunResult;
use App\Domain\StrategyCompiler\Registry\PassRegistry;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\FailingInputPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputHighPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputLowPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputTieAlphaPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputTieBravoPass;
use Tests\Unit\Domain\StrategyCompiler\Support\LoweringLatePass;
use Tests\Unit\Domain\StrategyCompiler\Support\RecordingAst;

class PassRunnerTest extends TestCase
{
    /**
     * The deterministic order expected for the fixture set:
     * phase asc → priority desc → name asc.
     */
    private const EXPECTED_ORDER = [
        'input_high',    // Input, 90
        'input_alpha',   // Input, 50, name tiebreak before bravo
        'input_bravo',   // Input, 50
        'input_low',     // Input, 10
        'lowering_late', // Lowering, 99 — phase dominates priority → runs last
    ];

    private function context(): CompilerContext
    {
        return new CompilerContext('user_1', 'draft_1', StrategyCompilerConsts::COMPILER_VERSION);
    }

    /**
     * Registry seeded in a deliberately scrambled registration order to prove
     * the runner — not the registration order — determines execution order.
     */
    private function scrambledRegistry(): PassRegistry
    {
        $registry = new PassRegistry;
        $registry->register(LoweringLatePass::class);
        $registry->register(InputLowPass::class);
        $registry->register(InputTieBravoPass::class);
        $registry->register(InputHighPass::class);
        $registry->register(InputTieAlphaPass::class);

        return $registry;
    }

    public function test_orders_passes_by_phase_priority_name(): void
    {
        $runner = new PassRunner($this->scrambledRegistry());

        $names = array_map(static fn ($p) => $p->name(), $runner->orderedPasses());

        $this->assertSame(self::EXPECTED_ORDER, $names);
    }

    public function test_order_is_deterministic_across_many_runs(): void
    {
        $runner = new PassRunner($this->scrambledRegistry());

        for ($i = 0; $i < 200; $i++) {
            $result = $runner->run(new RecordingAst, $this->context());
            $this->assertSame(self::EXPECTED_ORDER, $result->orderedPassNames(), "run #$i diverged");
        }
    }

    public function test_each_pass_sees_state_left_by_prior_passes(): void
    {
        $runner = new PassRunner($this->scrambledRegistry());
        $ast = new RecordingAst;

        $result = $runner->run($ast, $this->context());

        // The AST accumulated each pass's name in execution order → later passes
        // observed the mutations of earlier passes (single threaded AST).
        $this->assertSame(self::EXPECTED_ORDER, $ast->getArrayCopy());
        $this->assertSame(self::EXPECTED_ORDER, $result->orderedPassNames());
    }

    public function test_run_is_idempotent_on_equal_input(): void
    {
        $runner = new PassRunner($this->scrambledRegistry());

        $a = $runner->run(new RecordingAst, $this->context());
        $b = $runner->run(new RecordingAst, $this->context());

        // Timing aside, the structural outcome is identical between runs.
        $this->assertSame($a->orderedPassNames(), $b->orderedPassNames());
        $this->assertSame($a->success(), $b->success());
        $this->assertSame(
            array_column($a->toArray()['results'], 'success'),
            array_column($b->toArray()['results'], 'success'),
        );
    }

    public function test_halts_on_critical_error(): void
    {
        $registry = new PassRegistry;
        $registry->register(FailingInputPass::class); // Input, 100 → runs first, fails
        $registry->register(InputHighPass::class);    // Input, 90  → should never run

        $ast = new RecordingAst;
        $result = (new PassRunner($registry, haltOnError: true))->run($ast, $this->context());

        $this->assertTrue($result->halted());
        $this->assertFalse($result->success());
        $this->assertSame(['failing_input'], $result->orderedPassNames());
        // The high-priority pass after the failure never touched the AST.
        $this->assertSame(['failing_input'], $ast->getArrayCopy());
    }

    public function test_continues_past_error_when_halt_disabled(): void
    {
        $registry = new PassRegistry;
        $registry->register(FailingInputPass::class);
        $registry->register(InputHighPass::class);

        $result = (new PassRunner($registry, haltOnError: false))->run(new RecordingAst, $this->context());

        $this->assertFalse($result->halted());
        $this->assertFalse($result->success()); // a pass failed, so the run did not fully succeed
        $this->assertSame(['failing_input', 'input_high'], $result->orderedPassNames());
    }

    public function test_run_result_is_json_serializable_and_shows_order(): void
    {
        $runner = new PassRunner($this->scrambledRegistry());
        $result = $runner->run(new RecordingAst, $this->context());

        $this->assertInstanceOf(PassRunResult::class, $result);

        $json = json_encode($result->toArray());
        $this->assertIsString($json);

        $decoded = json_decode($json, true);
        $this->assertSame(self::EXPECTED_ORDER, $decoded['ordered_pass_names']);
        $this->assertFalse($decoded['halted']);
        $this->assertTrue($decoded['success']);
        $this->assertCount(5, $decoded['results']);
        // Trace timing fields are present for auditability.
        $this->assertArrayHasKey('duration_micros', $decoded['results'][0]['trace']);
    }

    public function test_empty_registry_produces_empty_successful_run(): void
    {
        $result = (new PassRunner(new PassRegistry))->run(new RecordingAst, $this->context());

        $this->assertSame([], $result->orderedPassNames());
        $this->assertFalse($result->halted());
        $this->assertTrue($result->success());
    }
}
