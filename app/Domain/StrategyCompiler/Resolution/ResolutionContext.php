<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;

/**
 * ResolutionContext is the read-only environment a resolver resolves within:
 * the Symbol Table and the scope from which resolution is requested (so lexical
 * lookup can walk to ancestor scopes).
 *
 * The context exposes the table for *lookup only* — resolution must never
 * mutate the Symbol Table.
 */
final class ResolutionContext
{
    public function __construct(
        private readonly SymbolTable $symbolTable,
        private readonly string $scopeId = SymbolTable::ROOT_SCOPE,
    ) {}

    public function symbolTable(): SymbolTable
    {
        return $this->symbolTable;
    }

    public function scopeId(): string
    {
        return $this->scopeId;
    }
}
