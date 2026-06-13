<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\Enums\Operator;
use InvalidArgumentException;

/**
 * Parses a strategy ruleset (the DSL JSON stored in strategy_definitions.ruleset) into
 * typed structures (Validation context, Mode A). Phase A2 parses the indicators + the entry
 * tree only; exits are parsed in a later phase. Pure, no evaluation.
 */
final class RulesetParser
{
    /** @return IndicatorSpec[] */
    public function indicators(array $ruleset): array
    {
        $specs = [];
        foreach ($ruleset['indicators'] ?? [] as $name => $def) {
            $specs[] = new IndicatorSpec(
                name: (string) $name,
                fn: strtolower((string) ($def['fn'] ?? '')),
                input: strtolower((string) ($def['input'] ?? 'close')),
                period: isset($def['period']) ? (int) $def['period'] : null,
            );
        }

        return $specs;
    }

    public function entry(array $ruleset): ConditionGroup
    {
        if (! isset($ruleset['entry'])) {
            throw new InvalidArgumentException('Ruleset has no entry block.');
        }

        return $this->group($ruleset['entry']);
    }

    private function group(array $node): ConditionGroup
    {
        $mode = isset($node[ConditionGroup::ANY]) ? ConditionGroup::ANY : ConditionGroup::ALL;
        $children = [];
        foreach ($node[$mode] ?? [] as $child) {
            $children[] = (isset($child[ConditionGroup::ALL]) || isset($child[ConditionGroup::ANY]))
                ? $this->group($child)
                : $this->comparison($child);
        }

        return new ConditionGroup($mode, $children);
    }

    private function comparison(array $node): Comparison
    {
        $operator = Operator::tryFrom(strtolower((string) ($node['op'] ?? '')));
        if ($operator === null) {
            throw new InvalidArgumentException("Unknown operator [{$node['op']}] in condition.");
        }

        $right = $node['right'] ?? null;
        $isNumeric = is_numeric($right);

        return new Comparison(
            left: (string) ($node['left'] ?? ''),
            operator: $operator,
            rightRef: $isNumeric ? null : (string) $right,
            rightValue: $isNumeric ? (float) $right : null,
        );
    }
}
