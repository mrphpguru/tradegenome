<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\ConfidenceTier;
use Carbon\CarbonImmutable;

/**
 * A subject's full validation evidence (Validation context) — overall metrics plus the
 * per-regime split, the thing the product surfaces ("54% overall; 68% trending, 44%
 * ranging"). Derive-on-read; built by the scorecard (a later phase).
 */
final readonly class ValidationScore
{
    /** @param RegimeMetrics[] $byRegime */
    public function __construct(
        public string $subject,
        public ValidationMetrics $overall,
        public array $byRegime,
        public ConfidenceTier $confidence,
        public CarbonImmutable $asOf,
    ) {}
}
