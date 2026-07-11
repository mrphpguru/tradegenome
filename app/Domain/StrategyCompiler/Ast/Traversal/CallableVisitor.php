<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;
use Closure;

/**
 * CallableVisitor adapts a plain callback into a {@see NodeVisitor}, so callers
 * can run one-off traversals without writing a visitor class. It backs the
 * {@see NodeTraversalUtils} helpers.
 */
final class CallableVisitor implements NodeVisitor
{
    /** @var Closure(StrategyNode): void */
    private readonly Closure $callback;

    /**
     * @param  callable(StrategyNode): void  $callback
     */
    public function __construct(callable $callback)
    {
        $this->callback = Closure::fromCallable($callback);
    }

    public function visit(StrategyNode $node): void
    {
        ($this->callback)($node);
    }
}
