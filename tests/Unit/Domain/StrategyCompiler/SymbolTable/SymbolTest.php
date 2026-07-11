<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\SymbolTable;

use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use PHPUnit\Framework\TestCase;

class SymbolTest extends TestCase
{
    public function test_exposes_fields_and_serializes(): void
    {
        $symbol = new Symbol('sym_abc', 'var', 'capital', 'root', ['type' => 'money']);

        $this->assertSame('sym_abc', $symbol->symbolId());
        $this->assertSame('var', $symbol->category());
        $this->assertSame('capital', $symbol->name());
        $this->assertSame('root', $symbol->scopeId());
        $this->assertSame(['type' => 'money'], $symbol->attributes());

        $this->assertSame([
            'symbol_id' => 'sym_abc',
            'category' => 'var',
            'name' => 'capital',
            'scope_id' => 'root',
            'attributes' => ['type' => 'money'],
        ], $symbol->toArray());
    }
}
