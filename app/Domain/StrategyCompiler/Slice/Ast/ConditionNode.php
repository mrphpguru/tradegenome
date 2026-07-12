<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * ConditionNode — a boolean gate wrapping an expression subtree.
 *
 * MVP-001 VALIDATION SCAFFOLDING (see {@see StrategyRoot}).
 */
final class ConditionNode extends StrategyNode
{
    public const TYPE = 'condition';

    /**
     * @param  array<int, StrategyNode>  $children
     */
    public function __construct(NodeIdGenerator $ids, NodeProvenance $provenance, array $children = [])
    {
        parent::__construct($ids->forNode(self::TYPE, [], $children), $provenance, $children);
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Behavioral;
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
