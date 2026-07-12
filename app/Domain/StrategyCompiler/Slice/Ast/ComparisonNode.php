<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * ComparisonNode — a binary comparison (e.g. ">") over two operand children
 * (left, right).
 *
 * MVP-001 VALIDATION SCAFFOLDING (see {@see StrategyRoot}). No operator
 * validation here — that is a semantic concern, out of scope for the slice.
 */
final class ComparisonNode extends StrategyNode
{
    public const TYPE = 'comparison';

    /**
     * @param  array<int, StrategyNode>  $children  The operands, in order (left, right).
     */
    public function __construct(
        NodeIdGenerator $ids,
        NodeProvenance $provenance,
        private readonly string $operator,
        array $children = [],
    ) {
        parent::__construct(
            $ids->forNode(self::TYPE, ['operator' => $operator], $children),
            $provenance,
            $children,
        );
    }

    public function operator(): string
    {
        return $this->operator;
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Expression;
    }

    public function nodeType(): string
    {
        return self::TYPE;
    }

    protected function payload(): array
    {
        return ['operator' => $this->operator];
    }
}
