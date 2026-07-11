<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Ast\Construction;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * Test-only node that derives its own identity via the AST construction
 * infrastructure (SC-ENG-006), demonstrating the pattern real business nodes
 * will follow: compute the content-addressed id from your own type + payload +
 * children, then hand it to the immutable base.
 */
final class ConstructedNode extends StrategyNode
{
    /**
     * @param  array<int, StrategyNode>  $children
     */
    public function __construct(
        NodeIdGenerator $ids,
        NodeProvenance $provenance,
        private readonly string $value = '',
        array $children = [],
    ) {
        parent::__construct(
            $ids->forNode('constructed', ['value' => $value], $children),
            $provenance,
            $children,
        );
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Structural;
    }

    public function nodeType(): string
    {
        return 'constructed';
    }

    protected function payload(): array
    {
        return ['value' => $this->value];
    }
}
