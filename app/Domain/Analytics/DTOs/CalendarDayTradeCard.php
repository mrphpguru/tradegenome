<?php

namespace App\Domain\Analytics\DTOs;

use Carbon\CarbonImmutable;

/**
 * One row in the Portfolio Calendar day-detail panel — represents
 * a single trade idea closed (in whole or in part) on a trading day.
 *
 * Two flavours, same DTO:
 *   - **Grouped**: an ExecutionGroup with N legs that closed on this
 *     day. `executionGroupId` is set; `glyph` = 'group'.
 *   - **Standalone**: a single StrategyExecution with no group.
 *     `executionGroupId` is null; `glyph` = 'long' | 'short'.
 *
 * Built by App\Domain\Analytics\Queries\TradeCardsForDay and rendered
 * by App\Livewire\Calendar\DayDetailPanel.
 */
final readonly class CalendarDayTradeCard
{
    public function __construct(
        public ?int $executionGroupId,
        public string $label,
        public string $glyph,                 // 'group' | 'long' | 'short'
        public int $legCount,
        public string $netPnl,                // decimal string
        public ?string $avgR,                 // decimal string or null
        public CarbonImmutable $openedAt,
        public CarbonImmutable $closedAt,
        public int $unreviewedLegCount,
        public int $totalLegCount,
        /** @var array<int, int> StrategyExecution ids in chronological order */
        public array $legExecutionIds,
    ) {
    }

    public function isGroup(): bool
    {
        return $this->executionGroupId !== null;
    }

    public function isFullyReviewed(): bool
    {
        return $this->unreviewedLegCount === 0;
    }
}
