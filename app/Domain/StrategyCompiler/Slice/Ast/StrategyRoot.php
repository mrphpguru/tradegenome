<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * StrategyRoot — the root container node of the MVP-001 slice AST.
 *
 * MVP-001 VALIDATION SCAFFOLDING. Temporary; lives only to prove the compiler
 * can build a concrete AST from the sentence "Buy when Close > EMA(5)". The
 * general Strategy-root node type is a later taxonomy story. Nothing outside
 * `Slice/` may depend on this.
 *
 * Its content-addressed id is derived via {@see NodeIdGenerator} (SC-ENG-006).
 */
final class StrategyRoot extends StrategyNode
{
    public const TYPE = 'strategy';

    /**
     * @param  array<int, StrategyNode>  $children
     */
    public function __construct(NodeIdGenerator $ids, NodeProvenance $provenance, array $children = [])
    {
        parent::__construct($ids->forNode(self::TYPE, [], $children), $provenance, $children);
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Root;
    }

    public function nodeType(): string
    {
        return self::TYPE;
    }

    protected function payload(): array
    {
        return [];
    }
}
