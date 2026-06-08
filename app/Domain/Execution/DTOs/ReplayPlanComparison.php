<?php

namespace App\Domain\Execution\DTOs;

/**
 * Per-execution "did I follow my plan?" placeholder for one leg of a replay.
 * Holds the planned figures captured at decision time alongside the
 * facts that actually occurred. It states both columns; it does not score
 * adherence or judge the gap.
 */
final readonly class ReplayPlanComparison
{
    public function __construct(
        public int $executionId,
        public string $symbol,
        public ?string $plannedEntry,
        public ?string $plannedStop,
        public ?string $plannedTarget,
        public ?string $plannedQuantity,
        public ?string $actualEntry,
        public ?string $actualQuantity,
        public ?string $realizedPnl,
        public ?string $followedPlanLabel,
        public ?string $mistakeLabel,
    ) {}

    public function hasPlan(): bool
    {
        return $this->plannedEntry !== null
            || $this->plannedStop !== null
            || $this->plannedTarget !== null
            || $this->plannedQuantity !== null;
    }

    public function hasAnything(): bool
    {
        return $this->hasPlan()
            || $this->followedPlanLabel !== null
            || $this->actualEntry !== null;
    }
}
