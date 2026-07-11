<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Ast\Traversal;

use App\Domain\StrategyCompiler\Ast\StrategyNode;

/**
 * CountingVisitor is the reference visitor: it tallies how many nodes were seen,
 * broken down by node type. It is business-agnostic (it keys on the public
 * `nodeType()` tag) and read-only, demonstrating the visitor pattern without
 * any concrete node types.
 */
final class CountingVisitor implements NodeVisitor
{
    private int $total = 0;

    /** @var array<string, int> */
    private array $countsByType = [];

    public function visit(StrategyNode $node): void
    {
        $this->total++;
        $type = $node->nodeType();
        $this->countsByType[$type] = ($this->countsByType[$type] ?? 0) + 1;
    }

    public function total(): int
    {
        return $this->total;
    }

    /**
     * @return array<string, int>
     */
    public function countsByType(): array
    {
        return $this->countsByType;
    }

    public function countOf(string $nodeType): int
    {
        return $this->countsByType[$nodeType] ?? 0;
    }
}
