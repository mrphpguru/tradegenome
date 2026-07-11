<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\Resolution\Reference;
use App\Domain\StrategyCompiler\Resolution\ReferenceResolver;
use App\Domain\StrategyCompiler\Resolution\ResolutionContext;
use App\Domain\StrategyCompiler\Resolution\ResolutionDiagnostic;
use App\Domain\StrategyCompiler\Resolution\ResolverRegistry;
use App\Domain\StrategyCompiler\Resolution\SymbolTableResolver;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Resolution\FixedResolver;

class ReferenceResolverTest extends TestCase
{
    private function tableWith(string $category, string $name): SymbolTable
    {
        $table = new SymbolTable;
        $table->register(SymbolTable::ROOT_SCOPE, $category, $name);

        return $table;
    }

    /**
     * @return array{0: ReferenceResolver, 1: ResolutionContext}
     */
    private function pipeline(SymbolTable $table): array
    {
        $registry = new ResolverRegistry;
        $registry->register(new SymbolTableResolver);

        return [new ReferenceResolver($registry), new ResolutionContext($table)];
    }

    public function test_resolves_a_reference_via_the_symbol_table(): void
    {
        $table = $this->tableWith('var', 'x');
        [$resolver, $context] = $this->pipeline($table);

        $result = $resolver->resolve(new Reference('var', 'x'), $context);

        $this->assertTrue($result->isResolved());
        $this->assertInstanceOf(Symbol::class, $result->symbol());
        $this->assertSame('x', $result->symbol()->name());
        $this->assertSame('symbol_table', $result->resolvedBy());
    }

    public function test_unresolved_reference_produces_deterministic_diagnostic(): void
    {
        $table = new SymbolTable;
        [$resolver, $context] = $this->pipeline($table);

        $result = $resolver->resolve(new Reference('var', 'missing'), $context);

        $this->assertFalse($result->isResolved());
        $this->assertNull($result->symbol());
        $this->assertCount(1, $result->diagnostics());
        $this->assertSame(ResolutionDiagnostic::UNRESOLVED_REFERENCE, $result->diagnostics()[0]->code());

        // Deterministic: resolving the same missing reference again is identical.
        $again = $resolver->resolve(new Reference('var', 'missing'), $context);
        $this->assertSame(
            $result->diagnostics()[0]->toArray(),
            $again->diagnostics()[0]->toArray(),
        );
    }

    public function test_composition_first_matching_resolver_wins(): void
    {
        $preset = new Symbol('sym_fixed', 'special', 'thing', 'root');
        $registry = new ResolverRegistry;
        $registry->register(new FixedResolver('special', 'special', $preset)); // handles 'special'
        $registry->register(new SymbolTableResolver);                          // catch-all

        $resolver = new ReferenceResolver($registry);
        $context = new ResolutionContext(new SymbolTable);

        $result = $resolver->resolve(new Reference('special', 'thing'), $context);

        $this->assertTrue($result->isResolved());
        $this->assertSame('special', $result->resolvedBy());
        $this->assertSame($preset, $result->symbol());
    }

    public function test_composition_falls_through_when_resolver_returns_null(): void
    {
        $table = $this->tableWith('var', 'x');
        $registry = new ResolverRegistry;
        // Willing (category 'var') but yields null → pipeline should fall through.
        $registry->register(new FixedResolver('null_var', 'var', null));
        $registry->register(new SymbolTableResolver);

        $resolver = new ReferenceResolver($registry);
        $result = $resolver->resolve(new Reference('var', 'x'), new ResolutionContext($table));

        $this->assertTrue($result->isResolved());
        $this->assertSame('symbol_table', $result->resolvedBy());
    }

    public function test_resolution_never_mutates_the_symbol_table(): void
    {
        $table = $this->tableWith('var', 'x');
        $before = $table->toArray();
        [$resolver, $context] = $this->pipeline($table);

        $resolver->resolve(new Reference('var', 'x'), $context);      // hit
        $resolver->resolve(new Reference('var', 'nope'), $context);   // miss

        $this->assertSame($before, $table->toArray());
        $this->assertSame(1, $table->count());
    }

    public function test_resolve_all_preserves_order(): void
    {
        $table = new SymbolTable;
        $table->register(SymbolTable::ROOT_SCOPE, 'var', 'a');
        $table->register(SymbolTable::ROOT_SCOPE, 'var', 'b');
        [$resolver, $context] = $this->pipeline($table);

        $results = $resolver->resolveAll([
            new Reference('var', 'a'),
            new Reference('var', 'missing'),
            new Reference('var', 'b'),
        ], $context);

        $this->assertCount(3, $results);
        $this->assertTrue($results[0]->isResolved());
        $this->assertFalse($results[1]->isResolved());
        $this->assertTrue($results[2]->isResolved());
    }

    public function test_lexical_resolution_uses_context_scope(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');
        $table->register(SymbolTable::ROOT_SCOPE, 'var', 'capital');

        $registry = new ResolverRegistry;
        $registry->register(new SymbolTableResolver);
        $resolver = new ReferenceResolver($registry);

        // Resolving from the child scope finds the ancestor symbol lexically.
        $result = $resolver->resolve(
            new Reference('var', 'capital'),
            new ResolutionContext($table, 'root/entry'),
        );

        $this->assertTrue($result->isResolved());
        $this->assertSame('capital', $result->symbol()->name());
    }
}
