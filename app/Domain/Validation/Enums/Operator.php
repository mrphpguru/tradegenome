<?php

namespace App\Domain\Validation\Enums;

/**
 * Comparison operator in a strategy entry condition (Validation context). Pure vocabulary —
 * evaluation against a bar stream is the StrategyEvaluator's job (Mode A, a later phase).
 */
enum Operator: string
{
    case GreaterThan     = 'gt';
    case LessThan        = 'lt';
    case GreaterOrEqual  = 'gte';
    case LessOrEqual     = 'lte';
    case CrossesAbove    = 'crosses_above';
    case CrossesBelow    = 'crosses_below';

    public function label(): string
    {
        return match ($this) {
            self::GreaterThan    => '>',
            self::LessThan       => '<',
            self::GreaterOrEqual => '>=',
            self::LessOrEqual    => '<=',
            self::CrossesAbove   => 'crosses above',
            self::CrossesBelow   => 'crosses below',
        };
    }
}
