<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\Enums\Operator;

/**
 * Evaluates a condition tree at a single bar index against a map of series (Validation
 * context, Mode A). Pure, stateless. A comparison is false if either side is null (an
 * indicator still in warmup) — so a strategy can't fire before its indicators are valid.
 * `crosses_*` look back one bar.
 */
final class ConditionEvaluator
{
    /**
     * @param  array<string, array<int, float|null>>  $series  ref name → index-aligned values
     */
    public function evaluate(ConditionGroup|Comparison|ConsecutiveCondition $node, array $series, int $index): bool
    {
        if ($node instanceof ConditionGroup) {
            return $node->mode === ConditionGroup::ANY
                ? $this->anyTrue($node->children, $series, $index)
                : $this->allTrue($node->children, $series, $index);
        }

        if ($node instanceof ConsecutiveCondition) {
            return $this->consecutive($node, $series, $index);
        }

        return $this->compare($node, $series, $index);
    }

    private function consecutive(ConsecutiveCondition $node, array $series, int $index): bool
    {
        if ($index < $node->bars - 1) {
            return false; // not enough history for the streak
        }
        for ($k = 0; $k < $node->bars; $k++) {
            if (! $this->evaluate($node->condition, $series, $index - $k)) {
                return false;
            }
        }

        return true;
    }

    private function allTrue(array $children, array $series, int $index): bool
    {
        foreach ($children as $child) {
            if (! $this->evaluate($child, $series, $index)) {
                return false;
            }
        }

        return true;
    }

    private function anyTrue(array $children, array $series, int $index): bool
    {
        foreach ($children as $child) {
            if ($this->evaluate($child, $series, $index)) {
                return true;
            }
        }

        return false;
    }

    private function compare(Comparison $c, array $series, int $index): bool
    {
        $left = $series[$c->left][$index] ?? null;
        $right = $c->rightRef !== null ? ($series[$c->rightRef][$index] ?? null) : $c->rightValue;
        if ($left === null || $right === null) {
            return false;
        }

        return match ($c->operator) {
            Operator::GreaterThan    => $left > $right,
            Operator::LessThan       => $left < $right,
            Operator::GreaterOrEqual => $left >= $right,
            Operator::LessOrEqual    => $left <= $right,
            Operator::CrossesAbove   => $this->crosses($c, $series, $index, above: true),
            Operator::CrossesBelow   => $this->crosses($c, $series, $index, above: false),
        };
    }

    private function crosses(Comparison $c, array $series, int $index, bool $above): bool
    {
        if ($index === 0) {
            return false;
        }
        $prevLeft = $series[$c->left][$index - 1] ?? null;
        $prevRight = $c->rightRef !== null ? ($series[$c->rightRef][$index - 1] ?? null) : $c->rightValue;
        $left = $series[$c->left][$index];
        $right = $c->rightRef !== null ? $series[$c->rightRef][$index] : $c->rightValue;
        if ($prevLeft === null || $prevRight === null || $left === null || $right === null) {
            return false;
        }

        return $above
            ? ($prevLeft <= $prevRight && $left > $right)
            : ($prevLeft >= $prevRight && $left < $right);
    }
}
