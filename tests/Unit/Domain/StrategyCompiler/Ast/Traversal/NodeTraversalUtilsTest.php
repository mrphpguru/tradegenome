<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Ast\Traversal\NodeTraversalUtils;
use App\Domain\StrategyCompiler\Ast\Traversal\TraversalOrder;
use App\Domain\StrategyCompiler\Enum\NodeCategory;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal\AstTreeFixture;

class NodeTraversalUtilsTest extends TestCase
{
    public function test_walk_dfs_visits_in_pre_order(): void
    {
        $seen = [];
        NodeTraversalUtils::walkDfs(AstTreeFixture::sample(), static function (StrategyNode $n) use (&$seen): void {
            $seen[] = $n->nodeId();
        });

        $this->assertSame(['root', 'b1', 'l1', 'l2', 'b2', 'l3'], $seen);
    }

    public function test_walk_bfs_visits_level_by_level(): void
    {
        $seen = [];
        NodeTraversalUtils::walkBfs(AstTreeFixture::sample(), static function (StrategyNode $n) use (&$seen): void {
            $seen[] = $n->nodeId();
        });

        $this->assertSame(['root', 'b1', 'b2', 'l1', 'l2', 'l3'], $seen);
    }

    public function test_flatten_respects_order(): void
    {
        $pre = array_map(
            static fn (StrategyNode $n): string => $n->nodeId(),
            NodeTraversalUtils::flatten(AstTreeFixture::sample()),
        );
        $post = array_map(
            static fn (StrategyNode $n): string => $n->nodeId(),
            NodeTraversalUtils::flatten(AstTreeFixture::sample(), TraversalOrder::PostOrder),
        );

        $this->assertSame(['root', 'b1', 'l1', 'l2', 'b2', 'l3'], $pre);
        $this->assertSame(['l1', 'l2', 'b1', 'l3', 'b2', 'root'], $post);
    }

    public function test_find_nodes_filters_by_predicate(): void
    {
        $leaves = NodeTraversalUtils::findNodes(
            AstTreeFixture::sample(),
            static fn (StrategyNode $n): bool => $n->category() === NodeCategory::Expression,
        );

        $ids = array_map(static fn (StrategyNode $n): string => $n->nodeId(), $leaves);
        $this->assertSame(['l1', 'l2', 'l3'], $ids);
    }

    public function test_count_returns_total_nodes(): void
    {
        $this->assertSame(6, NodeTraversalUtils::count(AstTreeFixture::sample()));
    }

    public function test_node_path_returns_chain_from_root(): void
    {
        $path = NodeTraversalUtils::nodePath(AstTreeFixture::sample(), 'l2');

        $this->assertNotNull($path);
        $ids = array_map(static fn (StrategyNode $n): string => $n->nodeId(), $path);
        $this->assertSame(['root', 'b1', 'l2'], $ids);
    }

    public function test_node_path_returns_null_for_missing_node(): void
    {
        $this->assertNull(NodeTraversalUtils::nodePath(AstTreeFixture::sample(), 'nope'));
    }

    public function test_node_path_root_is_single_element(): void
    {
        $path = NodeTraversalUtils::nodePath(AstTreeFixture::sample(), 'root');

        $this->assertNotNull($path);
        $this->assertCount(1, $path);
        $this->assertSame('root', $path[0]->nodeId());
    }
}
