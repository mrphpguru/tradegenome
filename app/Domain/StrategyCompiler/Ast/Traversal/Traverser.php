<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * Traverser walks an AST subtree in a defined, deterministic order and
 * dispatches each node to a {@see NodeVisitor}.
 *
 * Traversal is read-only: implementations reach nodes only through the public
 * AST contract ({@see StrategyNode::children()}) and never mutate anything.
 */
interface Traverser
{
    public function traverse(StrategyNode $root, NodeVisitor $visitor): void;
}
