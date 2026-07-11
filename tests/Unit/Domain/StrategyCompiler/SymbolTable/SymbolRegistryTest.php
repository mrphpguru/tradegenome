<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\SymbolTable;

use App\Domain\StrategyCompiler\SymbolTable\DuplicateSymbolException;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use App\Domain\StrategyCompiler\SymbolTable\SymbolRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SymbolRegistryTest extends TestCase
{
    private function registry(): SymbolRegistry
    {
        return new SymbolRegistry('root');
    }

    public function test_registers_and_looks_up_a_symbol(): void
    {
        $registry = $this->registry();
        $symbol = $registry->register('var', 'x', ['type' => 'int']);

        $this->assertInstanceOf(Symbol::class, $symbol);
        $this->assertSame('var', $symbol->category());
        $this->assertSame('x', $symbol->name());
        $this->assertSame('root', $symbol->scopeId());
        $this->assertSame(['type' => 'int'], $symbol->attributes());

        $this->assertSame($symbol, $registry->lookup('var', 'x'));
        $this->assertSame($symbol, $registry->lookupById($symbol->symbolId()));
        $this->assertTrue($registry->has('var', 'x'));
    }

    public function test_rejects_duplicate_symbol(): void
    {
        $registry = $this->registry();
        $registry->register('var', 'x');

        $this->expectException(DuplicateSymbolException::class);
        $this->expectExceptionMessage('"var:x" is already registered in scope "root"');

        $registry->register('var', 'x');
    }

    public function test_same_name_different_category_is_not_a_duplicate(): void
    {
        $registry = $this->registry();
        $a = $registry->register('var', 'x');
        $b = $registry->register('func', 'x');

        $this->assertNotSame($a->symbolId(), $b->symbolId());
        $this->assertSame(2, $registry->count());
    }

    public function test_rejects_empty_category_or_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry()->register('', 'x');
    }

    public function test_lookup_returns_null_for_missing(): void
    {
        $registry = $this->registry();

        $this->assertNull($registry->lookup('var', 'missing'));
        $this->assertNull($registry->lookupById('sym_none'));
        $this->assertFalse($registry->has('var', 'missing'));
    }

    public function test_by_category_and_all(): void
    {
        $registry = $this->registry();
        $registry->register('var', 'x');
        $registry->register('var', 'y');
        $registry->register('func', 'f');

        $this->assertCount(2, $registry->byCategory('var'));
        $this->assertCount(1, $registry->byCategory('func'));
        $this->assertCount(3, $registry->all());
        $this->assertSame(3, $registry->count());
    }

    public function test_serialization_is_deterministic(): void
    {
        $build = function (): SymbolRegistry {
            $r = new SymbolRegistry('root');
            $r->register('var', 'b');
            $r->register('var', 'a');

            return $r;
        };

        // Sorted by symbol id → stable regardless of registration order.
        $this->assertSame($build()->toArray(), $build()->toArray());
        $this->assertSame('root', $build()->toArray()['scope_id']);
    }
}
