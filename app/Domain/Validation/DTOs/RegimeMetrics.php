<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Regime;

/**
 * One regime slice of a subject's performance (Validation context) — the metrics for trades
 * that occurred in a given market regime. The regime split (not the headline) is the point.
 */
final readonly class RegimeMetrics
{
    public function __construct(
        public Regime $regime,
        public ValidationMetrics $metrics,
    ) {}
}
