<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Ast\Traversal\NodeVisitor;

/**
 * Test visitor that records the id of each node in the exact order visited,
 * so tests can assert traversal ordering.
 */
final class OrderRecordingVisitor implements NodeVisitor
{
    /** @var array<int, string> */
    private array $order = [];

    public function visit(StrategyNode $node): void
    {
        $this->order[] = $node->nodeId();
    }

    /**
     * @return array<int, string>
     */
    public function order(): array
    {
        return $this->order;
    }
}
