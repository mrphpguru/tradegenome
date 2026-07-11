<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * NodeTraversalUtils are static helpers for one-off, read-only tree walks that
 * don't warrant a bespoke visitor class. They delegate to the traversers so
 * traversal order has a single source of truth.
 */
final class NodeTraversalUtils
{
    /**
     * Walk a subtree depth-first, invoking $fn on each node.
     *
     * @param  callable(StrategyNode): void  $fn
     */
    public static function walkDfs(
        StrategyNode $root,
        callable $fn,
        TraversalOrder $order = TraversalOrder::PreOrder,
    ): void {
        (new DepthFirstTraverser($order))->traverse($root, new CallableVisitor($fn));
    }

    /**
     * Walk a subtree breadth-first, invoking $fn on each node.
     *
     * @param  callable(StrategyNode): void  $fn
     */
    public static function walkBfs(StrategyNode $root, callable $fn): void
    {
        (new BreadthFirstTraverser)->traverse($root, new CallableVisitor($fn));
    }

    /**
     * Flatten a subtree into an ordered list (depth-first).
     *
     * @return array<int, StrategyNode>
     */
    public static function flatten(StrategyNode $root, TraversalOrder $order = TraversalOrder::PreOrder): array
    {
        $nodes = [];
        self::walkDfs($root, static function (StrategyNode $node) use (&$nodes): void {
            $nodes[] = $node;
        }, $order);

        return $nodes;
    }

    /**
     * All nodes (depth-first pre-order) matching a predicate.
     *
     * @param  callable(StrategyNode): bool  $predicate
     * @return array<int, StrategyNode>
     */
    public static function findNodes(StrategyNode $root, callable $predicate): array
    {
        $found = [];
        self::walkDfs($root, static function (StrategyNode $node) use (&$found, $predicate): void {
            if ($predicate($node)) {
                $found[] = $node;
            }
        });

        return $found;
    }

    /**
     * Total number of nodes in a subtree (inclusive of the root).
     */
    public static function count(StrategyNode $root): int
    {
        $count = 0;
        self::walkDfs($root, static function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /**
     * The path of nodes from $root down to the first node whose id matches
     * $targetNodeId (inclusive), or null if no such node exists.
     *
     * @return array<int, StrategyNode>|null
     */
    public static function nodePath(StrategyNode $root, string $targetNodeId): ?array
    {
        if ($root->nodeId() === $targetNodeId) {
            return [$root];
        }

        foreach ($root->children() as $child) {
            $sub = self::nodePath($child, $targetNodeId);
            if ($sub !== null) {
                return array_merge([$root], $sub);
            }
        }

        return null;
    }
}
