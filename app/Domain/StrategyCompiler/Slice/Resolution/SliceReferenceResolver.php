<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Resolution\ReferenceResolver;
use App\Domain\StrategyCompiler\Resolution\ResolutionContext;
use App\Domain\StrategyCompiler\Resolution\ResolverRegistry;
use App\Domain\StrategyCompiler\Resolution\SymbolTableResolver;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;

/**
 * SliceReferenceResolver orchestrates symbol population + reference resolution
 * for the slice, composing the existing compiler infrastructure without
 * duplicating any of it:
 *
 *   1. extract references from the AST ({@see SliceReferenceExtractor}, read-only);
 *   2. build a FRESH {@see SymbolTable} and populate it with the referenced
 *      symbols (the only mutation, on a table owned by this compilation);
 *   3. resolve every reference against that table via the SC-ENG-010
 *      {@see ReferenceResolver} + {@see SymbolTableResolver} (read-only);
 *   4. aggregate into a {@see SymbolResolutionReport}.
 *
 * Deterministic; never mutates the AST; never touches an existing/shared symbol
 * table. No Laravel, no AI, no Draft/Version/persistence.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class SliceReferenceResolver
{
    public function __construct(
        private readonly SliceReferenceExtractor $extractor = new SliceReferenceExtractor,
    ) {}

    public function resolve(StrategyAst $ast): SymbolResolutionReport
    {
        $bindings = $this->extractor->extract($ast);

        // A fresh symbol table for every compilation — never a shared one.
        $symbolTable = new SymbolTable;
        foreach ($bindings as $binding) {
            $reference = $binding->reference();
            // Populate each referenced symbol once (dedup identical references).
            if ($symbolTable->lookupLocal(SymbolTable::ROOT_SCOPE, $reference->category(), $reference->name()) === null) {
                $symbolTable->register(
                    SymbolTable::ROOT_SCOPE,
                    $reference->category(),
                    $reference->name(),
                    $binding->attributes(),
                );
            }
        }

        $registry = new ResolverRegistry;
        $registry->register(new SymbolTableResolver);
        $registry->freeze();

        $resolver = new ReferenceResolver($registry);
        $context = new ResolutionContext($symbolTable, SymbolTable::ROOT_SCOPE);

        $resolutions = array_map(
            static fn (ReferenceBinding $binding) => $resolver->resolve($binding->reference(), $context),
            $bindings,
        );

        return new SymbolResolutionReport($resolutions, $symbolTable);
    }
}
