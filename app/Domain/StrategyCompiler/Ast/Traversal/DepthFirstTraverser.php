<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * DepthFirstTraverser walks a subtree depth-first, in either pre-order
 * (root before children) or post-order (children before root).
 *
 * Deterministic: children are visited in their declared order. Read-only: only
 * `children()` is read; nodes are never mutated.
 */
final class DepthFirstTraverser implements Traverser
{
    public function __construct(
        private readonly TraversalOrder $order = TraversalOrder::PreOrder,
    ) {}

    public function traverse(StrategyNode $root, NodeVisitor $visitor): void
    {
        if ($this->order === TraversalOrder::PreOrder) {
            $visitor->visit($root);
        }

        foreach ($root->children() as $child) {
            $this->traverse($child, $visitor);
        }

        if ($this->order === TraversalOrder::PostOrder) {
            $visitor->visit($root);
        }
    }
}
