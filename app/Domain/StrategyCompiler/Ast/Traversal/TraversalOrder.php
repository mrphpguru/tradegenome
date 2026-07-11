<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

/**
 * TraversalOrder selects when a depth-first traversal visits a parent relative
 * to its children.
 */
enum TraversalOrder
{
    /** Visit the parent before its children (root-first). */
    case PreOrder;

    /** Visit the parent after its children (leaves-first). */
    case PostOrder;
}
