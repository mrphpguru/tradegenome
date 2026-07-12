<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Ast\StrategyAst;
use App\Domain\StrategyCompiler\Ast\StrategyNode;
use App\Domain\StrategyCompiler\Ast\Traversal\NodeTraversalUtils;
use App\Domain\StrategyCompiler\Enum\NodeCategory;
use App\Domain\StrategyCompiler\Resolution\Reference;
use App\Domain\StrategyCompiler\Slice\Ast\IndicatorReference;
use App\Domain\StrategyCompiler\Slice\Ast\MarketFieldReference;

/**
 * SliceReferenceExtractor walks the AST (reusing the SC-ENG-003 traversal
 * utilities) and turns each slice reference node into a {@see ReferenceBinding}
 * — a {@see Reference} to resolve plus the symbol attributes to populate.
 *
 * Read-only: it never mutates the AST. The traversal order (DFS pre-order) makes
 * the extracted list deterministic.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class SliceReferenceExtractor
{
    /**
     * @return array<int, ReferenceBinding>
     */
    public function extract(StrategyAst $ast): array
    {
        $referenceNodes = NodeTraversalUtils::findNodes(
            $ast->root(),
            static fn (StrategyNode $node): bool => $node->category() === NodeCategory::Reference,
        );

        $bindings = [];
        foreach ($referenceNodes as $node) {
            $binding = $this->bind($node);
            if ($binding !== null) {
                $bindings[] = $binding;
            }
        }

        return $bindings;
    }

    private function bind(StrategyNode $node): ?ReferenceBinding
    {
        if ($node instanceof MarketFieldReference) {
            return new ReferenceBinding(
                new Reference('market', $node->field(), $node->nodeId()),
                ['field' => $node->field()],
            );
        }

        if ($node instanceof IndicatorReference) {
            $name = sprintf('%s(%d)', $node->function(), $node->period());

            return new ReferenceBinding(
                new Reference('indicator', $name, $node->nodeId()),
                ['function' => $node->function(), 'period' => $node->period()],
            );
        }

        return null;
    }
}
