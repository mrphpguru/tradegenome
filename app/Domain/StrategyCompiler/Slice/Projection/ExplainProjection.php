<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Projection;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Ast\Traversal\NodeTraversalUtils;
use App\Domain\StrategyCompiler\Slice\Ast\ComparisonNode;
use App\Domain\StrategyCompiler\Slice\Ast\EntryNode;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;
use App\Domain\StrategyCompiler\Slice\Resolution\SymbolResolutionReport;

/**
 * ExplainProjection derives ordered, descriptive fragments tracing the strategy
 * from source → AST → symbols → canonical. Facts only (no advice, no causal
 * language). Deterministic; read-only.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class ExplainProjection
{
    /**
     * @return array<int, string>
     */
    public function project(string $input, StrategyAst $ast, SymbolResolutionReport $resolution): array
    {
        $fragments = [sprintf('Parsed "%s".', $input)];

        foreach ($ast->root()->children() as $entry) {
            if (! $entry instanceof EntryNode) {
                continue;
            }

            $fragments[] = sprintf('Built one entry "%s" (%s) gated by a single condition.', $entry->entryName(), $entry->side());

            $comparisons = NodeTraversalUtils::findNodes(
                $entry,
                static fn (StrategyNode $node): bool => $node instanceof ComparisonNode,
            );
            $comparison = $comparisons[0] ?? null;
            if ($comparison instanceof ComparisonNode) {
                $fragments[] = sprintf(
                    'The condition compares %s %s %s.',
                    $this->describe($comparison->children()[0] ?? null),
                    $comparison->operator(),
                    $this->describe($comparison->children()[1] ?? null),
                );
                $fragments[] = sprintf(
                    'Projected canonical entry "%s" (%s) with comparison "%s".',
                    $entry->entryName(),
                    $entry->side(),
                    $comparison->operator(),
                );
            }
        }

        $resolved = [];
        foreach ($resolution->resolutions() as $result) {
            if ($result->isResolved()) {
                $resolved[] = $result->reference()->label();
            }
        }
        if ($resolved !== []) {
            $fragments[] = 'Resolved '.implode(', ', $resolved).'.';
        }

        return $fragments;
    }

    private function describe(?StrategyNode $node): string
    {
        if ($node instanceof MarketFieldReference) {
            return sprintf('%s (market field)', ucfirst($node->field()));
        }

        if ($node instanceof IndicatorReference) {
            return sprintf('%s(%d) (indicator, period %d)', strtoupper($node->function()), $node->period(), $node->period());
        }

        return $node?->nodeType() ?? 'unknown';
    }
}
