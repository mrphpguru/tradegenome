<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * BreadthFirstTraverser walks a subtree level by level (the root, then all of
 * its children, then all grandchildren, …).
 *
 * Deterministic: within a level, children are enqueued in their declared order.
 * Read-only: only `children()` is read; nodes are never mutated.
 */
final class BreadthFirstTraverser implements Traverser
{
    public function traverse(StrategyNode $root, NodeVisitor $visitor): void
    {
        /** @var array<int, StrategyNode> $queue */
        $queue = [$root];

        while ($queue !== []) {
            $node = array_shift($queue);
            $visitor->visit($node);

            foreach ($node->children() as $child) {
                $queue[] = $child;
            }
        }
    }
}
