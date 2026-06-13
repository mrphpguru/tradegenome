<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\Operator;
use InvalidArgumentException;

/**
 * Parses a strategy ruleset (the DSL JSON stored in strategy_definitions.ruleset) into
 * typed structures (Validation context, Mode A): indicators, the entry tree, the directional
 * thesis, and the exit side (signal / stop / target / time). Pure, no evaluation.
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

    /** The strategy's directional thesis; defaults to a long (bull) position. */
    public function direction(array $ruleset): Direction
    {
        return Direction::tryFrom(strtolower((string) ($ruleset['direction'] ?? 'bull'))) ?? Direction::Bull;
    }

    public function exits(array $ruleset): ExitSpec
    {
        $exit = $ruleset['exit'] ?? [];

        // A bare condition tree (`{any|all: [...]}`) is shorthand for a signal-only exit.
        if (isset($exit[ConditionGroup::ALL]) || isset($exit[ConditionGroup::ANY])) {
            return new ExitSpec(signal: $this->group($exit));
        }

        return new ExitSpec(
            signal: isset($exit['signal']) ? $this->group($exit['signal']) : null,
            stop: isset($exit['stop']) ? $this->barrier($exit['stop']) : null,
            target: isset($exit['target']) ? $this->barrier($exit['target']) : null,
            timeBars: isset($exit['time']['bars']) ? max(1, (int) $exit['time']['bars']) : null,
        );
    }

    private function barrier(array $node): BarrierSpec
    {
        return new BarrierSpec(
            points: isset($node['points']) ? (float) $node['points'] : null,
            pct: isset($node['pct']) ? (float) $node['pct'] : null,
            atrRef: isset($node['atr']) ? (string) $node['atr'] : null,
            atrMult: isset($node['mult']) ? (float) $node['mult'] : 1.0,
        );
    }

    private function group(array $node): ConditionGroup
    {
        $mode = isset($node[ConditionGroup::ANY]) ? ConditionGroup::ANY : ConditionGroup::ALL;
        $children = [];
        foreach ($node[$mode] ?? [] as $child) {
            if (isset($child['consecutive'])) {
                $children[] = $this->consecutive($child['consecutive']);
            } elseif (isset($child[ConditionGroup::ALL]) || isset($child[ConditionGroup::ANY])) {
                $children[] = $this->group($child);
            } else {
                $children[] = $this->comparison($child);
            }
        }

        return new ConditionGroup($mode, $children);
    }

    private function consecutive(array $node): ConsecutiveCondition
    {
        $condition = $node['condition'] ?? [];
        $inner = (isset($condition[ConditionGroup::ALL]) || isset($condition[ConditionGroup::ANY]))
            ? $this->group($condition)
            : $this->comparison($condition);

        return new ConsecutiveCondition($inner, max(1, (int) ($node['bars'] ?? 1)));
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
