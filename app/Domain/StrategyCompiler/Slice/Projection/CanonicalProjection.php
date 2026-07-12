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
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use App\Domain\StrategyCompiler\SymbolTable\SymbolTable;

/**
 * CanonicalProjection derives the execution-shaped payload directly from the
 * resolved AST — the canonical *shape* downstream systems would consume,
 * carrying resolved symbol ids and no presentational data.
 *
 * Derived directly (not lowered from a Version, no authorization); deterministic
 * (symbol ids + ast id are content-addressed). Read-only; never mutates the AST.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class CanonicalProjection
{
    /**
     * @return array<string, mixed>
     */
    public function project(StrategyAst $ast, SymbolResolutionReport $resolution): array
    {
        $entries = [];
        foreach ($ast->root()->children() as $node) {
            if ($node instanceof EntryNode) {
                $entries[] = [
                    'id' => $node->entryName(),
                    'side' => $node->side(),
                    'when' => $this->condition($node, $resolution),
                ];
            }
        }

        return [
            'compiler_version' => StrategyCompilerConsts::COMPILER_VERSION,
            'ast_id' => $ast->astId(),
            'entries' => $entries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function condition(EntryNode $entry, SymbolResolutionReport $resolution): array
    {
        $comparisons = NodeTraversalUtils::findNodes(
            $entry,
            static fn (StrategyNode $node): bool => $node instanceof ComparisonNode,
        );

        $comparison = $comparisons[0] ?? null;
        if (! $comparison instanceof ComparisonNode) {
            return [];
        }

        return [
            'op' => $comparison->operator(),
            'left' => $this->operand($comparison->children()[0] ?? null, $resolution),
            'right' => $this->operand($comparison->children()[1] ?? null, $resolution),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function operand(?StrategyNode $node, SymbolResolutionReport $resolution): array
    {
        if ($node instanceof MarketFieldReference) {
            return [
                'ref' => 'market:'.$node->field(),
                'symbol_id' => $this->symbolId($resolution, 'market', $node->field()),
            ];
        }

        if ($node instanceof IndicatorReference) {
            $name = sprintf('%s(%d)', $node->function(), $node->period());

            return [
                'ref' => 'indicator:'.$name,
                'symbol_id' => $this->symbolId($resolution, 'indicator', $name),
                'params' => ['period' => $node->period()],
            ];
        }

        return ['ref' => $node?->nodeType() ?? 'unknown'];
    }

    private function symbolId(SymbolResolutionReport $resolution, string $category, string $name): ?string
    {
        return $resolution->symbolTable()
            ->lookup(SymbolTable::ROOT_SCOPE, $category, $name)
            ?->symbolId();
    }
}
