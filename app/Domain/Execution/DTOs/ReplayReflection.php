<?php

namespace App\Domain\Execution\DTOs;

use Illuminate\Support\Collection;

/**
 * Read-only rollup of review + journal state for one replay session.
 * Reflects what is present in the record — no scoring, no interpretation.
 */
final readonly class ReplayReflection
{
    /**
     * @param Collection<int, string> $mistakeLabels
     * @param Collection<int, string> $strengthLabels
     * @param Collection<int, string> $journalPreviews
     */
    public function __construct(
        public int $reviewedLegCount,
        public int $unreviewedLegCount,
        public ?string $latestLesson,
        public ?string $dominantEmotionLabel,
        public ?string $followedPlanLabel,
        public Collection $mistakeLabels,
        public Collection $strengthLabels,
        public Collection $journalPreviews,
    ) {}

    public function hasContent(): bool
    {
        return $this->reviewedLegCount > 0
            || $this->latestLesson !== null
            || $this->journalPreviews->isNotEmpty();
    }
}
