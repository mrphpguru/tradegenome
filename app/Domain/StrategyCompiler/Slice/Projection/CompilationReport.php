<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Projection;

/**
 * CompilationReport is the read-only aggregate summary of one compilation: the
 * input, identity/determinism metadata (AST id, canonical hash), and resolution
 * status. It is the "Compilation Report" the Labs page surfaces and the
 * determinism check asserts on (all fields are content-derived → byte-stable).
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class CompilationReport
{
    public function __construct(
        private readonly string $input,
        private readonly string $astId,
        private readonly bool $fullyResolved,
        private readonly int $referenceCount,
        private readonly int $symbolCount,
        private readonly int $diagnosticCount,
        private readonly string $canonicalHash,
    ) {}

    public function input(): string
    {
        return $this->input;
    }

    public function astId(): string
    {
        return $this->astId;
    }

    public function fullyResolved(): bool
    {
        return $this->fullyResolved;
    }

    public function referenceCount(): int
    {
        return $this->referenceCount;
    }

    public function symbolCount(): int
    {
        return $this->symbolCount;
    }

    public function diagnosticCount(): int
    {
        return $this->diagnosticCount;
    }

    public function canonicalHash(): string
    {
        return $this->canonicalHash;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'input' => $this->input,
            'ast_id' => $this->astId,
            'fully_resolved' => $this->fullyResolved,
            'reference_count' => $this->referenceCount,
            'symbol_count' => $this->symbolCount,
            'diagnostic_count' => $this->diagnosticCount,
            'canonical_hash' => $this->canonicalHash,
        ];
    }
}
