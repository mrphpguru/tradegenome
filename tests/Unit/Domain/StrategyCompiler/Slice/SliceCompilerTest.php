<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice;

use App\Domain\StrategyCompiler\Slice\Parser\UnsupportedStrategyException;
use App\Domain\StrategyCompiler\Slice\SliceCompiler;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class SliceCompilerTest extends TestCase
{
    private function clock(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-12T00:00:00+00:00');
    }

    public function test_compiles_the_sentence_into_artifacts(): void
    {
        $compilation = (new SliceCompiler)->compile('Buy when Close > EMA(5)', $this->clock());

        $this->assertSame('Buy when Close > EMA(5)', $compilation->input());
        $this->assertTrue($compilation->resolution()->isFullyResolved());
        $this->assertSame('Strategy', $compilation->builderProjection()->label());
        $this->assertSame(2, $compilation->resolution()->symbolTable()->count());
    }

    public function test_throws_on_unsupported_input(): void
    {
        $this->expectException(UnsupportedStrategyException::class);
        (new SliceCompiler)->compile('Sell when Close < RSI(14)');
    }

    public function test_is_deterministic_with_a_fixed_clock(): void
    {
        $compiler = new SliceCompiler;

        $a = $compiler->compile('Buy when Close > EMA(5)', $this->clock());
        $b = $compiler->compile('Buy when Close > EMA(5)', $this->clock());

        $this->assertSame($a->ast()->toArray(), $b->ast()->toArray());
        $this->assertSame($a->builderProjection()->toArray(), $b->builderProjection()->toArray());
        $this->assertSame($a->resolution()->toArray(), $b->resolution()->toArray());
    }
}
