<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Ast;

use App\Domain\StrategyCompiler\Ast\Construction\NodeIdGenerator;
use App\Domain\StrategyCompiler\Ast\NodeProvenance;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Enum\NodeCategory;

/**
 * IndicatorReference — a leaf reference to an indicator with a period
 * (e.g. EMA(5)).
 *
 * MVP-001 VALIDATION SCAFFOLDING (see {@see StrategyRoot}). It carries the
 * indicator function name + period; it resolves to an `indicator` symbol during
 * MVP-001-03. No indicator math here — that is deliberately out of scope.
 */
final class IndicatorReference extends StrategyNode
{
    public const TYPE = 'indicator';

    public function __construct(
        NodeIdGenerator $ids,
        NodeProvenance $provenance,
        private readonly string $function,
        private readonly int $period,
    ) {
        parent::__construct(
            $ids->forNode(self::TYPE, ['function' => $function, 'period' => $period], []),
            $provenance,
            [],
        );
    }

    public function function(): string
    {
        return $this->function;
    }

    public function period(): int
    {
        return $this->period;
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
        return ['function' => $this->function, 'period' => $this->period];
    }
}
