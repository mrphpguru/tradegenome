<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Resolution\ResolutionDiagnostic;
use App\Domain\StrategyCompiler\Resolution\ResolutionResult;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;

/**
 * SymbolResolutionReport is the read-only output of the slice's symbol
 * population + reference resolution step: the per-reference resolution results,
 * the (freshly populated) symbol table, and the aggregated diagnostics. It is
 * the "Symbol Resolution" artifact the Strategy Compiler (Labs) page surfaces.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class SymbolResolutionReport
{
    /**
     * @param  array<int, ResolutionResult>  $resolutions
     */
    public function __construct(
        private readonly array $resolutions,
        private readonly SymbolTable $symbolTable,
    ) {}

    /**
     * @return array<int, ResolutionResult>
     */
    public function resolutions(): array
    {
        return $this->resolutions;
    }

    public function symbolTable(): SymbolTable
    {
        return $this->symbolTable;
    }

    public function isFullyResolved(): bool
    {
        foreach ($this->resolutions as $resolution) {
            if (! $resolution->isResolved()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, ResolutionDiagnostic>
     */
    public function diagnostics(): array
    {
        $diagnostics = [];
        foreach ($this->resolutions as $resolution) {
            foreach ($resolution->diagnostics() as $diagnostic) {
                $diagnostics[] = $diagnostic;
            }
        }

        return $diagnostics;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'fully_resolved' => $this->isFullyResolved(),
            'resolutions' => array_map(
                static fn (ResolutionResult $result): array => $result->toArray(),
                $this->resolutions,
            ),
            'symbols' => array_map(
                static fn (Symbol $symbol): array => $symbol->toArray(),
                $this->symbolTable->all(),
            ),
            'diagnostics' => array_map(
                static fn (ResolutionDiagnostic $diagnostic): array => $diagnostic->toArray(),
                $this->diagnostics(),
            ),
        ];
    }
}
