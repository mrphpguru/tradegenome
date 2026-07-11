<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Enum;

/**
 * NodeCategory is the closed, foundational taxonomy of AST node kinds.
 *
 * These are the *categories* from the node taxonomy (SC-1_07): the structural
 * shape of the tree, not the concrete business node types (Entry, Exit,
 * Condition, …), which are open-ended and named by each node's `nodeType()`
 * string in later stories.
 *
 * A node declares which category it belongs to; the category is stable and
 * enumerable, whereas concrete types are extensible without touching this enum.
 */
enum NodeCategory: string
{
    /** The single top-level anchor of a strategy tree. */
    case Root = 'root';

    /** Structural containers (Entry, Exit, Position, Risk, Session, Filter). */
    case Structural = 'structural';

    /** Behavioral nodes (Action, Trigger, Condition). */
    case Behavioral = 'behavioral';

    /** Expression primitives (Comparison, Logical, Aggregation, Window). */
    case Expression = 'expression';

    /** Reference nodes (Indicator, Market, Symbol/Variable references). */
    case Reference = 'reference';

    /** Non-executable notes and diagnostics (Annotation, Validation). */
    case Annotation = 'annotation';
}
