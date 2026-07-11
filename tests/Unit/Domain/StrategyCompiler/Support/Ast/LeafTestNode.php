<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Ast;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * Test-only concrete leaf node (no children) used to exercise the abstract
 * StrategyNode base. Real business node types arrive in later stories.
 */
final class LeafTestNode extends StrategyNode
{
    public function __construct(
        string $nodeId,
        NodeProvenance $provenance,
        private readonly string $value = '',
    ) {
        parent::__construct($nodeId, $provenance, []);
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Expression;
    }

    public function nodeType(): string
    {
        return 'test_leaf';
    }

    protected function payload(): array
    {
        return ['value' => $this->value];
    }
}
