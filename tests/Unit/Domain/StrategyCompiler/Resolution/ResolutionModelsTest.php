<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\Resolution\Reference;
use App\Domain\StrategyCompiler\Resolution\ResolutionDiagnostic;
use App\Domain\StrategyCompiler\Resolution\ResolutionResult;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use PHPUnit\Framework\TestCase;

class ResolutionModelsTest extends TestCase
{
    public function test_reference_fields_and_label(): void
    {
        $ref = new Reference('indicator', 'ema', 'node_1');

        $this->assertSame('indicator', $ref->category());
        $this->assertSame('ema', $ref->name());
        $this->assertSame('node_1', $ref->origin());
        $this->assertSame('indicator:ema', $ref->label());
        $this->assertSame(
            ['category' => 'indicator', 'name' => 'ema', 'origin' => 'node_1'],
            $ref->toArray(),
        );
    }

    public function test_unresolved_diagnostic_is_deterministic(): void
    {
        $ref = new Reference('var', 'x');
        $a = ResolutionDiagnostic::unresolved($ref);
        $b = ResolutionDiagnostic::unresolved($ref);

        $this->assertSame(ResolutionDiagnostic::UNRESOLVED_REFERENCE, $a->code());
        $this->assertSame('No resolver could resolve reference "var:x".', $a->message());
        $this->assertSame($a->toArray(), $b->toArray());
    }

    public function test_resolved_result(): void
    {
        $ref = new Reference('var', 'x');
        $symbol = new Symbol('sym_1', 'var', 'x', 'root');
        $result = ResolutionResult::resolved($ref, $symbol, 'symbol_table');

        $this->assertTrue($result->isResolved());
        $this->assertSame($symbol, $result->symbol());
        $this->assertSame('symbol_table', $result->resolvedBy());
        $this->assertSame([], $result->diagnostics());
        $this->assertTrue($result->toArray()['resolved']);
    }

    public function test_unresolved_result_carries_diagnostics(): void
    {
        $ref = new Reference('var', 'x');
        $result = ResolutionResult::unresolved($ref, ResolutionDiagnostic::unresolved($ref));

        $this->assertFalse($result->isResolved());
        $this->assertNull($result->symbol());
        $this->assertNull($result->resolvedBy());
        $this->assertCount(1, $result->diagnostics());
        $this->assertFalse($result->toArray()['resolved']);
    }
}
