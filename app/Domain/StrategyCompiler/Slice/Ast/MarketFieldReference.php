<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * MarketFieldReference — a leaf reference to a market data field (e.g. "close").
 *
 * MVP-001 VALIDATION SCAFFOLDING (see {@see StrategyRoot}). It resolves to a
 * `market` symbol during MVP-001-03; here it only carries the field name.
 */
final class MarketFieldReference extends StrategyNode
{
    public const TYPE = 'market_field';

    public function __construct(NodeIdGenerator $ids, NodeProvenance $provenance, private readonly string $field)
    {
        parent::__construct($ids->forNode(self::TYPE, ['field' => $field], []), $provenance, []);
    }

    public function field(): string
    {
        return $this->field;
    }

    public function category(): NodeCategory
    {
        return NodeCategory::Reference;
    }

    public function nodeType(): string
    {
        return self::TYPE;
    }

    protected function payload(): array
    {
        return ['field' => $this->field];
    }
}
