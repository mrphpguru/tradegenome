<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Ast;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * Test-only concrete container node (holds ordered children) used to exercise
 * parent/child containment and recursive serialization on the abstract base.
 */
final class ContainerTestNode extends StrategyNode
{
    /**
     * @param  array<int, StrategyNode>  $children
     */
    public function __construct(
        string $nodeId,
        NodeProvenance $provenance,
        array $children = [],
        private readonly string $label = '',
    ) {
        parent::__construct($nodeId, $provenance, $children);
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Structural;
    }

    public function nodeType(): string
    {
        return 'test_container';
    }

    protected function payload(): array
    {
        return ['label' => $this->label];
    }
}
