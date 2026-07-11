<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\ContainerTestNode;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\LeafTestNode;

/**
 * Builds a fixed, known-shape tree for traversal tests:
 *
 *            root
 *           /    \
 *         b1      b2
 *        /  \      \
 *      l1    l2     l3
 *
 * Pre-order DFS : root, b1, l1, l2, b2, l3
 * Post-order DFS: l1, l2, b1, l3, b2, root
 * BFS (level)   : root, b1, b2, l1, l2, l3
 */
final class AstTreeFixture
{
    public static function sample(): ContainerTestNode
    {
        $prov = new NodeProvenance('sc-1.0.0');

        $b1 = new ContainerTestNode('b1', $prov, [
            new LeafTestNode('l1', $prov),
            new LeafTestNode('l2', $prov),
        ]);

        $b2 = new ContainerTestNode('b2', $prov, [
            new LeafTestNode('l3', $prov),
        ]);

        return new ContainerTestNode('root', $prov, [$b1, $b2]);
    }
}
