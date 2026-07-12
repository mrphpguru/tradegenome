<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Slice\Ast\ComparisonNode;
use App\Domain\StrategyCompiler\Slice\Ast\ConditionNode;
use App\Domain\StrategyCompiler\Slice\Ast\EntryNode;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;
use App\Domain\StrategyCompiler\Slice\Ast\StrategyRoot;

/**
 * BuilderProjection derives a read-only, human-labelled {@see BuilderBlock} tree
 * from the AST — the trader-first "how a builder would show it" view. Pure and
 * deterministic; it never mutates the AST.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class BuilderProjection
{
    public function project(StrategyAst $ast): BuilderBlock
    {
        return $this->block($ast->root());
    }

    private function block(StrategyNode $node): BuilderBlock
    {
        [$type, $label, $attributes] = $this->describe($node);

        return new BuilderBlock(
            $type,
            $label,
            $attributes,
            array_map(fn (StrategyNode $child): BuilderBlock => $this->block($child), $node->children()),
        );
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function describe(StrategyNode $node): array
    {
        return match (true) {
            $node instanceof StrategyRoot => ['strategy', 'Strategy', []],
            $node instanceof EntryNode => ['entry', ucfirst($node->entryName()), ['side' => $node->side()]],
            $node instanceof ConditionNode => ['condition', 'When', []],
            $node instanceof ComparisonNode => ['comparison', $node->operator(), ['operator' => $node->operator()]],
            $node instanceof MarketFieldReference => ['field', ucfirst($node->field()), ['field' => $node->field()]],
            $node instanceof IndicatorReference => [
                'indicator',
                sprintf('%s(%d)', strtoupper($node->function()), $node->period()),
                ['function' => $node->function(), 'period' => $node->period()],
            ],
            default => ['node', $node->nodeType(), []],
        };
    }
}
