<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\SymbolTable;

use App\Domain\StrategyCompiler\SymbolTable\DuplicateSymbolException;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SymbolTableTest extends TestCase
{
    public function test_has_a_root_scope(): void
    {
        $table = new SymbolTable;

        $this->assertSame('root', $table->rootScopeId());
        $this->assertTrue($table->hasScope('root'));
        $this->assertCount(1, $table->scopes());
    }

    public function test_declares_nested_scopes_with_path_ids(): void
    {
        $table = new SymbolTable;
        $entry = $table->declareScope('entry');
        $leg = $table->declareScope('leg', $entry->scopeId());

        $this->assertSame('root/entry', $entry->scopeId());
        $this->assertSame('root', $entry->parentId());
        $this->assertSame('root/entry/leg', $leg->scopeId());
        $this->assertSame('root/entry', $leg->parentId());
        $this->assertTrue($table->hasScope('root/entry/leg'));
    }

    public function test_declare_scope_rejects_unknown_parent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown parent scope "root/nope"');

        (new SymbolTable)->declareScope('x', 'root/nope');
    }

    public function test_declare_scope_rejects_duplicate(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');

        $this->expectException(DuplicateSymbolException::class);
        $this->expectExceptionMessage('Scope "root/entry" is already declared');

        $table->declareScope('entry');
    }

    public function test_registers_symbols_into_scopes(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');

        $rootSym = $table->register('root', 'var', 'capital');
        $entrySym = $table->register('root/entry', 'var', 'size');

        $this->assertSame('root', $rootSym->scopeId());
        $this->assertSame('root/entry', $entrySym->scopeId());
        $this->assertSame(2, $table->count());
        $this->assertCount(1, $table->symbolsInScope('root'));
        $this->assertCount(1, $table->symbolsInScope('root/entry'));
    }

    public function test_register_rejects_unknown_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown scope "root/ghost"');

        (new SymbolTable)->register('root/ghost', 'var', 'x');
    }

    public function test_lexical_lookup_sees_ancestors(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');
        $capital = $table->register('root', 'var', 'capital');

        // From the child scope, an unshadowed name resolves to the ancestor.
        $this->assertSame($capital, $table->lookup('root/entry', 'var', 'capital'));
        // Local lookup does not walk up.
        $this->assertNull($table->lookupLocal('root/entry', 'var', 'capital'));
    }

    public function test_inner_scope_shadows_outer(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');
        $outer = $table->register('root', 'var', 'x', ['scope' => 'outer']);
        $inner = $table->register('root/entry', 'var', 'x', ['scope' => 'inner']);

        $this->assertNotSame($outer->symbolId(), $inner->symbolId());
        // Lexical lookup from the inner scope returns the inner (shadowing) symbol.
        $this->assertSame($inner, $table->lookup('root/entry', 'var', 'x'));
        // From root, the outer symbol still resolves.
        $this->assertSame($outer, $table->lookup('root', 'var', 'x'));
    }

    public function test_lookup_by_id_is_global(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');
        $sym = $table->register('root/entry', 'var', 'size');

        $this->assertSame($sym, $table->lookupById($sym->symbolId()));
        $this->assertNull($table->lookupById('sym_missing'));
    }

    public function test_by_category_across_scopes(): void
    {
        $table = new SymbolTable;
        $table->declareScope('entry');
        $table->register('root', 'var', 'a');
        $table->register('root/entry', 'var', 'b');
        $table->register('root', 'func', 'f');

        $this->assertCount(2, $table->byCategory('var'));
        $this->assertCount(1, $table->byCategory('func'));
        $this->assertCount(3, $table->all());
    }

    public function test_registration_and_ids_are_deterministic(): void
    {
        $build = function (): SymbolTable {
            $t = new SymbolTable;
            $t->declareScope('entry');
            $t->register('root', 'var', 'capital', ['ccy' => 'INR']);
            $t->register('root/entry', 'var', 'size');

            return $t;
        };

        $this->assertSame($build()->toArray(), $build()->toArray());
    }

    public function test_tables_are_isolated_from_each_other(): void
    {
        $a = new SymbolTable;
        $b = new SymbolTable;
        $a->register('root', 'var', 'x');

        // A symbol registered in table A is invisible to table B.
        $this->assertSame(1, $a->count());
        $this->assertSame(0, $b->count());
        $this->assertNull($b->lookup('root', 'var', 'x'));
    }
}
