<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * EntryNode — a named entry (e.g. "buy", side "long") in the slice AST.
 *
 * MVP-001 VALIDATION SCAFFOLDING (see {@see StrategyRoot}).
 */
final class EntryNode extends StrategyNode
{
    public const TYPE = 'entry';

    /**
     * @param  array<int, StrategyNode>  $children
     */
    public function __construct(
        NodeIdGenerator $ids,
        NodeProvenance $provenance,
        private readonly string $name,
        private readonly string $side,
        array $children = [],
    ) {
        parent::__construct(
            $ids->forNode(self::TYPE, ['name' => $name, 'side' => $side], $children),
            $provenance,
            $children,
        );
    }

    public function entryName(): string
    {
        return $this->name;
    }

    public function side(): string
    {
        return $this->side;
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Structural;
    }

    public function nodeType(): string
    {
        return self::TYPE;
    }

    protected function payload(): array
    {
        return ['name' => $this->name, 'side' => $this->side];
    }
}
