<?php

namespace App\Domain\Validation\DTOs;

use Carbon\CarbonImmutable;

/**
 * A generated Mode-B validation report for an influencer over a window (Validation context).
 * Pure presentation carrier — it bundles an existing ValidationScore (V4) with the request
 * context and sample statistics. No scoring/metrics logic of its own; derive-on-read.
 */
final readonly class ValidationReport
{
    public function __construct(
        public string $influencer,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $horizonDays,
        public ValidationScore $score,
        public int $totalCalls,
        public int $scoredCalls,
        public int $pendingCalls,
        public CarbonImmutable $generatedAt,
    ) {}
}
