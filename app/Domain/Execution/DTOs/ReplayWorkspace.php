<?php

namespace App\Domain\Execution\DTOs;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final readonly class ReplayWorkspace
{
    /**
     * @param Collection<int, mixed> $executions
     * @param Collection<int, ReplayTimelineEvent> $timelineEvents
     * @param Collection<int, mixed> $signals
     * @param Collection<int, mixed> $journals
     * @param Collection<int, mixed> $evidence
     */
    public function __construct(
        public string $cardKey,
        public string $date,
        public string $dateLabel,
        public string $timezone,
        public bool $isGroup,
        public bool $notFound,
        public string $label,
        public ?string $strategyLabel,
        public ?string $versionLabel,
        public ?string $marketLabel,
        public ?string $environmentLabel,
        public ?string $statusLabel,
        public int $legCount,
        public ?CarbonImmutable $openedAt,
        public ?CarbonImmutable $closedAt,
        public float $totalPnl,
        public ?float $averageR,
        public int $reviewedLegCount,
        public int $unreviewedLegCount,
        public ?string $latestLesson,
        public ?string $journalPreview,
        public ?string $workspaceHref,
        public ?string $workspaceLabel,
        public Collection $executions,
        public Collection $timelineEvents,
        public Collection $signals,
        public Collection $journals,
        public Collection $evidence,
        public ?ReplayReflection $reflection = null,
        public Collection $planComparisons = new Collection(),
        public ?ReplayTradePlanComparison $tradePlanComparison = null,
    ) {}

    public function hasReviewGap(): bool
    {
        return $this->unreviewedLegCount > 0;
    }

    /**
     * Evidence grouped by category label, preserving capture order within
     * each group — the substrate for the timeline-adjacent gallery.
     *
     * @return Collection<string, Collection<int, mixed>>
     */
    public function evidenceByCategory(): Collection
    {
        return $this->evidence->groupBy(
            fn ($item) => $item->category?->label() ?? 'Other',
        );
    }
}
