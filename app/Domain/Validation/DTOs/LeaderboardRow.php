<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\ConfidenceTier;

/**
 * One influencer's line on the validation leaderboard (Validation context). A pure
 * projection of that influencer's overall ValidationMetrics for the window — no new
 * scoring. `scoredCalls` is the sample the metrics rest on (the honest denominator).
 */
final readonly class LeaderboardRow
{
    public function __construct(
        public string $handle,
        public string $name,
        public ?float $profitFactor,
        public ?float $winRate,
        public int $scoredCalls,
        public int $totalCalls,
        public ConfidenceTier $confidence,
    ) {}
}
