<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Pipeline;

use App\Domain\StrategyCompiler\Model\PassPhase;
use App\Domain\StrategyCompiler\Pass\NoopPass;
use App\Domain\StrategyCompiler\Pipeline\CompilerPipeline;
use App\Domain\StrategyCompiler\Pipeline\PipelineBuilder;
use App\Domain\StrategyCompiler\Pipeline\PipelineValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputHighPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputLowPass;
use Tests\Unit\Domain\StrategyCompiler\Support\LoweringLatePass;

class PipelineBuilderTest extends TestCase
{
    public function test_builds_a_pipeline_from_registered_passes(): void
    {
        $pipeline = PipelineBuilder::create()
            ->add(InputHighPass::class)
            ->add(LoweringLatePass::class)
            ->build();

        $this->assertInstanceOf(CompilerPipeline::class, $pipeline);
        $this->assertSame(2, $pipeline->count());
        $this->assertTrue($pipeline->has('input_high'));
        $this->assertTrue($pipeline->has('lowering_late'));
    }

    public function test_rejects_non_pass_class(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not implement');

        /** @phpstan-ignore-next-line intentionally wrong type for the test */
        PipelineBuilder::create()->add(stdClass::class);
    }

    public function test_detects_duplicate_pass(): void
    {
        $this->expectException(PipelineValidationException::class);
        $this->expectExceptionMessage('Duplicate pass "noop"');

        PipelineBuilder::create()
            ->add(NoopPass::class)
            ->add(NoopPass::class);
    }

    public function test_missing_required_phase_fails_build(): void
    {
        $this->expectException(PipelineValidationException::class);
        $this->expectExceptionMessage('missing a required phase: validation');

        PipelineBuilder::create()
            ->add(InputHighPass::class)
            ->requirePhase(PassPhase::Validation)
            ->build();
    }

    public function test_present_required_phase_passes_build(): void
    {
        $pipeline = PipelineBuilder::create()
            ->add(InputHighPass::class)
            ->add(LoweringLatePass::class)
            ->requirePhase(PassPhase::Input, PassPhase::Lowering)
            ->build();

        $this->assertSame(2, $pipeline->count());
    }

    public function test_build_is_deterministic_regardless_of_add_order(): void
    {
        $one = PipelineBuilder::create()
            ->add(LoweringLatePass::class)
            ->add(InputHighPass::class)
            ->add(InputLowPass::class)
            ->build();

        $two = PipelineBuilder::create()
            ->add(InputLowPass::class)
            ->add(InputHighPass::class)
            ->add(LoweringLatePass::class)
            ->build();

        $this->assertSame($one->passNames(), $two->passNames());
    }

    public function test_builder_cannot_be_reused_after_build(): void
    {
        $builder = PipelineBuilder::create()->add(NoopPass::class);
        $builder->build();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be reused');

        $builder->add(InputHighPass::class);
    }

    public function test_empty_pipeline_is_valid_without_required_phases(): void
    {
        $pipeline = PipelineBuilder::create()->build();

        $this->assertSame(0, $pipeline->count());
        $this->assertSame([], $pipeline->passNames());
    }
}
