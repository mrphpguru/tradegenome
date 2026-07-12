<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Slice\Projection\BuilderBlock;
use App\Domain\StrategyCompiler\Slice\Resolution\SymbolResolutionReport;

/**
 * SliceCompilation is the read-only result of compiling one strategy sentence:
 * the AST, the symbol-resolution report, and the projections. It grows as later
 * MVP-001 stories add projections (canonical → explain → compilation report);
 * for now it carries the Builder Projection.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class SliceCompilation
{
    public function __construct(
        private readonly string $input,
        private readonly StrategyAst $ast,
        private readonly SymbolResolutionReport $resolution,
        private readonly BuilderBlock $builderProjection,
    ) {}

    public function input(): string
    {
        return $this->input;
    }

    public function ast(): StrategyAst
    {
        return $this->ast;
    }

    public function resolution(): SymbolResolutionReport
    {
        return $this->resolution;
    }

    public function builderProjection(): BuilderBlock
    {
        return $this->builderProjection;
    }
}
