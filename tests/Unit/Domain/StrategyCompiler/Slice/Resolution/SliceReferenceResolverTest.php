<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Slice\Parser\MockStrategyParser;
use App\Domain\StrategyCompiler\Slice\Resolution\SliceReferenceExtractor;
use App\Domain\StrategyCompiler\Slice\Resolution\SliceReferenceResolver;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class SliceReferenceResolverTest extends TestCase
{
    private function ast(): StrategyAst
    {
        return (new MockStrategyParser)->parse('Buy when Close > EMA(5)', new DateTimeImmutable('2026-07-12T00:00:00+00:00'));
    }

    public function test_extracts_the_two_references_in_order(): void
    {
        $bindings = (new SliceReferenceExtractor)->extract($this->ast());

        $this->assertCount(2, $bindings);
        // DFS pre-order → market field (Close) before indicator (EMA).
        $this->assertSame('market', $bindings[0]->reference()->category());
        $this->assertSame('close', $bindings[0]->reference()->name());
        $this->assertSame(['field' => 'close'], $bindings[0]->attributes());

        $this->assertSame('indicator', $bindings[1]->reference()->category());
        $this->assertSame('ema(5)', $bindings[1]->reference()->name());
        $this->assertSame(['function' => 'ema', 'period' => 5], $bindings[1]->attributes());
    }

    public function test_resolves_all_references_against_a_fresh_symbol_table(): void
    {
        $report = (new SliceReferenceResolver)->resolve($this->ast());

        $this->assertTrue($report->isFullyResolved());
        $this->assertCount(2, $report->resolutions());
        $this->assertSame([], $report->diagnostics());

        // Both resolved by the base symbol-table resolver.
        foreach ($report->resolutions() as $resolution) {
            $this->assertTrue($resolution->isResolved());
            $this->assertSame('symbol_table', $resolution->resolvedBy());
        }

        // The fresh table was populated with exactly the two symbols.
        $this->assertSame(2, $report->symbolTable()->count());
        $this->assertNotNull($report->symbolTable()->lookup(SymbolTable::ROOT_SCOPE, 'market', 'close'));
        $this->assertNotNull($report->symbolTable()->lookup(SymbolTable::ROOT_SCOPE, 'indicator', 'ema(5)'));
    }

    public function test_a_fresh_symbol_table_is_built_per_compilation(): void
    {
        $resolver = new SliceReferenceResolver;
        $a = $resolver->resolve($this->ast());
        $b = $resolver->resolve($this->ast());

        // Independent table instances (no shared/mutated state between runs).
        $this->assertNotSame($a->symbolTable(), $b->symbolTable());
        $this->assertSame($a->symbolTable()->count(), $b->symbolTable()->count());
    }

    public function test_resolution_never_mutates_the_ast(): void
    {
        $ast = $this->ast();
        $before = $ast->toArray();

        (new SliceReferenceResolver)->resolve($ast);

        $this->assertSame($before, $ast->toArray());
    }

    public function test_report_is_deterministic(): void
    {
        $resolver = new SliceReferenceResolver;

        $this->assertSame(
            $resolver->resolve($this->ast())->toArray(),
            $resolver->resolve($this->ast())->toArray(),
        );
        $this->assertIsString(json_encode($resolver->resolve($this->ast())->toArray()));
    }

    public function test_report_to_array_shape(): void
    {
        $arr = (new SliceReferenceResolver)->resolve($this->ast())->toArray();

        $this->assertSame(['fully_resolved', 'resolutions', 'symbols', 'diagnostics'], array_keys($arr));
        $this->assertTrue($arr['fully_resolved']);
        $this->assertCount(2, $arr['resolutions']);
        $this->assertCount(2, $arr['symbols']);
        $this->assertSame([], $arr['diagnostics']);
    }
}
