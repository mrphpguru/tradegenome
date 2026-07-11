<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Construction;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * AstAssembler is the AST creation helper: it wraps a constructed root node into
 * a {@see StrategyAst} envelope with a deterministic, content-addressed astId.
 *
 * Because the astId derives from the root's (content-addressed) id and the
 * compiler version, assembling the same tree under the same compiler always
 * yields the same astId — the tree-level identity guarantee.
 */
final class AstAssembler
{
    public function __construct(
        private readonly NodeIdGenerator $ids,
    ) {}

    public function assemble(StrategyNode $root, string $compilerVersion): StrategyAst
    {
        return new StrategyAst(
            $this->ids->forAst($compilerVersion, $root->nodeId()),
            $compilerVersion,
            $root,
        );
    }
}
