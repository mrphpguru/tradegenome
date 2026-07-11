<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * NodeVisitor observes one node during a traversal.
 *
 * A visitor accumulates its own state (counts, collected nodes, …) and may
 * branch on the node's public shape (`nodeType()`, `category()`), but it MUST
 * NOT mutate the node — AST nodes are immutable value objects and traversal is
 * strictly read-only.
 *
 * A traverser ({@see Traverser}) decides the order and calls `visit()` once per
 * node. Type-specific double-dispatch (visitEntry/visitCondition/…) is
 * deliberately not modelled here: it requires concrete business node types,
 * which are out of scope for this framework.
 */
interface NodeVisitor
{
    /**
     * Observe a node. Implementations must not mutate it.
     */
    public function visit(StrategyNode $node): void;
}
