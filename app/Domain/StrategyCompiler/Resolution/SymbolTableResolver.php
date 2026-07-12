<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\SymbolTable\Symbol;

/**
 * SymbolTableResolver is the base, domain-neutral resolver: it resolves any
 * reference by lexical lookup in the Symbol Table (the reference's scope and
 * its ancestors), using the reference's category + name.
 *
 * It is a catch-all (`canResolve` is always true) intended to sit at the end of
 * the resolver order; specialised resolvers (later stories) register ahead of
 * it. It only reads the table — it never mutates it.
 */
final class SymbolTableResolver implements Resolver
{
    public function name(): string
    {
        return 'symbol_table';
    }

    public function canResolve(Reference $reference): bool
    {
        return true;
    }

    public function resolve(Reference $reference, ResolutionContext $context): ?Symbol
    {
        return $context->symbolTable()->lookup(
            $context->scopeId(),
            $reference->category(),
            $reference->name(),
        );
    }
}
