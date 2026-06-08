<?php

namespace App\Domain\Preparation\DTOs;

/**
 * One row of the daily process scorecard. `score` is a 0–100 process-
 * completion percentage, or null when the dimension does not apply to the
 * day (e.g. plan-adherence on a day with no reviewed trades). `detail`
 * states the underlying counts descriptively — it never judges them.
 */
final readonly class ScorecardDimension
{
    public function __construct(
        public string $key,
        public string $label,
        public ?int $score,
        public string $detail,
    ) {}

    public function isApplicable(): bool
    {
        return $this->score !== null;
    }
}
