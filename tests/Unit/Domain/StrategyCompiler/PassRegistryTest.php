<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Pass\NoopPass;
use App\Domain\StrategyCompiler\Registry\PassRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputHighPass;
use Tests\Unit\Domain\StrategyCompiler\Support\InputLowPass;

class PassRegistryTest extends TestCase
{
    public function test_registers_and_reports_passes(): void
    {
        $registry = new PassRegistry;
        $registry->register(NoopPass::class);
        $registry->register(InputHighPass::class);

        $this->assertSame(2, $registry->count());
        $this->assertTrue($registry->has('noop'));
        $this->assertTrue($registry->has('input_high'));
        $this->assertFalse($registry->has('missing'));
        $this->assertSame(
            ['noop' => NoopPass::class, 'input_high' => InputHighPass::class],
            $registry->passClasses(),
        );
    }

    public function test_rejects_non_pass_class(): void
    {
        $registry = new PassRegistry;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not implement');

        /** @phpstan-ignore-next-line intentionally wrong type for the test */
        $registry->register(stdClass::class);
    }

    public function test_rejects_duplicate_name(): void
    {
        $registry = new PassRegistry;
        $registry->register(NoopPass::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already registered');

        $registry->register(NoopPass::class);
    }

    public function test_freeze_blocks_further_registration(): void
    {
        $registry = new PassRegistry;
        $registry->register(InputHighPass::class);

        $this->assertFalse($registry->isFrozen());
        $registry->freeze();
        $this->assertTrue($registry->isFrozen());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('frozen');

        $registry->register(InputLowPass::class);
    }

    public function test_instances_are_fresh_each_call(): void
    {
        $registry = new PassRegistry;
        $registry->register(NoopPass::class);

        $first = $registry->instances();
        $second = $registry->instances();

        $this->assertCount(1, $first);
        $this->assertInstanceOf(NoopPass::class, $first[0]);
        // Fresh instances → passes cannot carry state between runs.
        $this->assertNotSame($first[0], $second[0]);
    }
}
