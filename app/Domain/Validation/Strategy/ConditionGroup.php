<?php

namespace App\Domain\Validation\Strategy;

/**
 * A logical group of conditions (Validation context, Mode A): `all` (AND) or `any` (OR) of
 * children, each a Comparison or a nested ConditionGroup. The entry/exit trees are built
 * from these.
 */
final readonly class ConditionGroup
{
    public const ALL = 'all';

    public const ANY = 'any';

    /** @param array<int, Comparison|ConditionGroup|ConsecutiveCondition> $children */
    public function __construct(
        public string $mode,
        public array $children,
    ) {}
}
