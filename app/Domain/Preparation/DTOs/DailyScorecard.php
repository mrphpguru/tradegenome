<?php

namespace App\Domain\Preparation\DTOs;

/**
 * The daily process scorecard (roadmap Phase 9) — process quality, not P&L.
 * Derived on read from facts that already exist (prep completeness, whether
 * trades were taken against a plan and carried a stop, whether closed trades
 * were reviewed / reflected on). No table, no caching.
 *
 * `overall` is the truncated mean of the *applicable* dimension scores
 * (bcmath ethos: truncate, never round up to flatter the day).
 */
final readonly class DailyScorecard
{
    /**
     * @param array<int, ScorecardDimension> $dimensions
     */
    public function __construct(
        public ?int $overall,
        public array $dimensions,
        public int $applicableCount,
    ) {}

    public function hasScore(): bool
    {
        return $this->overall !== null;
    }
}
