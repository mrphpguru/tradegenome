<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Pipeline;

use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Pipeline\CompilerPipeline;
use App\Domain\StrategyCompiler\Pipeline\PipelineBuilder;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputHighPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputLowPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputTieAlphaPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputTieBravoPass;
use Tests\Unit\Domain\StrategyCompiler\Support\LoweringLatePass;
use Tests\Unit\Domain\StrategyCompiler\Support\RecordingAst;

class CompilerPipelineTest extends TestCase
{
    private function context(): CompilerContext
    {
        return new CompilerContext('user_1', 'draft_1', StrategyCompilerConsts::COMPILER_VERSION);
    }

    private function fullPipeline(): CompilerPipeline
    {
        // Added in a scrambled order to prove the pipeline imposes canonical order.
        return PipelineBuilder::create()
            ->add(LoweringLatePass::class)
            ->add(InputLowPass::class)
            ->add(InputTieBravoPass::class)
            ->add(InputHighPass::class)
            ->add(InputTieAlphaPass::class)
            ->build();
    }

    public function test_passes_are_in_canonical_order(): void
    {
        $this->assertSame(
            ['input_high', 'input_alpha', 'input_bravo', 'input_low', 'lowering_late'],
            $this->fullPipeline()->passNames(),
        );
    }

    public function test_phases_are_distinct_and_ordered(): void
    {
        $this->assertSame(
            [PassPhase::Input, PassPhase::Lowering],
            $this->fullPipeline()->phases(),
        );
    }

    public function test_passes_by_phase_groups_correctly(): void
    {
        $pipeline = $this->fullPipeline();

        $inputNames = array_map(static fn ($p) => $p->name(), $pipeline->passesByPhase(PassPhase::Input));
        $loweringNames = array_map(static fn ($p) => $p->name(), $pipeline->passesByPhase(PassPhase::Lowering));

        $this->assertSame(['input_high', 'input_alpha', 'input_bravo', 'input_low'], $inputNames);
        $this->assertSame(['lowering_late'], $loweringNames);
        $this->assertSame([], $pipeline->passesByPhase(PassPhase::Validation));
    }

    public function test_run_delegates_to_ordered_execution(): void
    {
        $ast = new RecordingAst;
        $result = $this->fullPipeline()->run($ast, $this->context());

        $this->assertSame(
            ['input_high', 'input_alpha', 'input_bravo', 'input_low', 'lowering_late'],
            $result->orderedPassNames(),
        );
        // Single AST threaded through in canonical order.
        $this->assertSame(
            ['input_high', 'input_alpha', 'input_bravo', 'input_low', 'lowering_late'],
            $ast->getArrayCopy(),
        );
    }

    public function test_run_is_reproducible(): void
    {
        $pipeline = $this->fullPipeline();

        for ($i = 0; $i < 100; $i++) {
            $result = $pipeline->run(new RecordingAst, $this->context());
            $this->assertSame(
                ['input_high', 'input_alpha', 'input_bravo', 'input_low', 'lowering_late'],
                $result->orderedPassNames(),
                "run #$i diverged",
            );
        }
    }

    public function test_pipeline_is_immutable(): void
    {
        // No mutators, and its only state is a readonly runner.
        $ref = new ReflectionClass(CompilerPipeline::class);
        $this->assertTrue($ref->getProperty('runner')->isReadOnly());

        $mutators = array_filter(
            $ref->getMethods(),
            static fn ($m) => str_starts_with($m->getName(), 'add')
                || str_starts_with($m->getName(), 'set')
                || str_starts_with($m->getName(), 'with'),
        );
        $this->assertSame([], $mutators);
    }
}
