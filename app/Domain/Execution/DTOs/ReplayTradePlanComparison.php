<?php

namespace App\Domain\Execution\DTOs;

/**
 * Trade-idea-level "what did I plan this morning vs what happened?" for a
 * replay. Unlike {@see ReplayPlanComparison} (per-leg, from the execution's
 * own planned_* fields), this compares against the morning Preparation
 * TradePlan the execution was linked to: the bias, conviction and the
 * scenario the trader actually traded, beside the realized outcome.
 *
 * It states both sides. It does not score the gap or judge adherence.
 */
final readonly class ReplayTradePlanComparison
{
    public function __construct(
        public int $tradePlanId,
        public string $symbol,
        public ?string $prepDateLabel,
        public ?string $biasLabel,
        public ?int $conviction,
        public ?string $scenarioTypeLabel,
        public ?string $plannedEntry,
        public ?string $plannedStop,
        public ?string $plannedTarget,
        public ?string $plannedRiskReward,
        public ?string $actualEntry,
        public ?string $realizedPnl,
        public ?string $realizedR,
        public ?string $followedPlanLabel,
    ) {}

    public function hasPlannedLevels(): bool
    {
        return $this->plannedEntry !== null
            || $this->plannedStop !== null
            || $this->plannedTarget !== null;
    }
}
