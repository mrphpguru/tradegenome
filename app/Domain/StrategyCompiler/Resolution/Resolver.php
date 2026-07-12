<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\SymbolTable\Symbol;

/**
 * Resolver is the pluggable contract for resolving a {@see Reference} to a
 * {@see Symbol}. Implementations are composable and independently testable: a
 * resolver declares (via {@see canResolve()}) which references it handles and
 * attempts resolution (via {@see resolve()}), returning the resolved symbol or
 * null.
 *
 * Resolvers must be deterministic and must never mutate the Symbol Table (they
 * read it through the {@see ResolutionContext}). Diagnostics for unresolved
 * references are produced by the pipeline ({@see ReferenceResolver}), not here.
 */
interface Resolver
{
    /**
     * Stable, unique resolver identity (used for registry keys + diagnostics).
     */
    public function name(): string;

    /**
     * Whether this resolver is willing to attempt the given reference.
     */
    public function canResolve(Reference $reference): bool;

    /**
     * Attempt to resolve the reference. Returns the symbol, or null if this
     * resolver cannot resolve it (the pipeline then falls through to the next).
     */
    public function resolve(Reference $reference, ResolutionContext $context): ?Symbol;
}
