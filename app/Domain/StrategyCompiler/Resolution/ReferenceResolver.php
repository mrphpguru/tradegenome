<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

/**
 * ReferenceResolver is the deterministic resolution pipeline. It composes the
 * registered resolvers: for a reference, it tries each resolver in registration
 * order, and the first resolver that both {@see Resolver::canResolve()} and
 * produces a symbol wins. If a willing resolver returns null, resolution falls
 * through to the next (composition / fallback). If none produce a symbol, the
 * result is unresolved with a deterministic diagnostic.
 *
 * Resolution is read-only: it never mutates the Symbol Table.
 */
final class ReferenceResolver
{
    public function __construct(
        private readonly ResolverRegistry $registry,
    ) {}

    public function resolve(Reference $reference, ResolutionContext $context): ResolutionResult
    {
        foreach ($this->registry->resolvers() as $resolver) {
            if (! $resolver->canResolve($reference)) {
                continue;
            }

            $symbol = $resolver->resolve($reference, $context);
            if ($symbol !== null) {
                return ResolutionResult::resolved($reference, $symbol, $resolver->name());
            }
        }

        return ResolutionResult::unresolved($reference, ResolutionDiagnostic::unresolved($reference));
    }

    /**
     * Resolve many references, preserving order.
     *
     * @param  array<int, Reference>  $references
     * @return array<int, ResolutionResult>
     */
    public function resolveAll(array $references, ResolutionContext $context): array
    {
        return array_map(
            fn (Reference $reference): ResolutionResult => $this->resolve($reference, $context),
            $references,
        );
    }
}
