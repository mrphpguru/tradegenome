<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\SymbolTable\Symbol;

/**
 * ResolutionResult is the immutable outcome of resolving one reference: either
 * a resolved symbol (with the name of the resolver that produced it) or an
 * unresolved result carrying deterministic diagnostics.
 */
final class ResolutionResult
{
    /**
     * @param  array<int, ResolutionDiagnostic>  $diagnostics
     */
    private function __construct(
        private readonly Reference $reference,
        private readonly ?Symbol $symbol,
        private readonly ?string $resolvedBy,
        private readonly array $diagnostics,
    ) {}

    public static function resolved(Reference $reference, Symbol $symbol, string $resolvedBy): self
    {
        return new self($reference, $symbol, $resolvedBy, []);
    }

    public static function unresolved(Reference $reference, ResolutionDiagnostic ...$diagnostics): self
    {
        return new self($reference, null, null, array_values($diagnostics));
    }

    public function isResolved(): bool
    {
        return $this->symbol !== null;
    }

    public function reference(): Reference
    {
        return $this->reference;
    }

    public function symbol(): ?Symbol
    {
        return $this->symbol;
    }

    /**
     * The name of the resolver that resolved the reference, or null if unresolved.
     */
    public function resolvedBy(): ?string
    {
        return $this->resolvedBy;
    }

    /**
     * @return array<int, ResolutionDiagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'resolved' => $this->isResolved(),
            'reference' => $this->reference->toArray(),
            'resolved_by' => $this->resolvedBy,
            'symbol' => $this->symbol?->toArray(),
            'diagnostics' => array_map(
                static fn (ResolutionDiagnostic $diagnostic): array => $diagnostic->toArray(),
                $this->diagnostics,
            ),
        ];
    }
}
