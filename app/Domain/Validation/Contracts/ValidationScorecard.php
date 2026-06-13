<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\DTOs\ValidationScore;
use App\Domain\Validation\Enums\MetricBasis;

/**
 * Rolls a subject's scored outcomes into a ValidationScore — overall metrics plus the
 * per-regime split that is the product's point (Validation context). Derive-on-read; never
 * persisted. `basis` is auto-detected when null (R if every scored call has a stop, else
 * percent). Mode B feeds CallOutcome[]; Mode A will feed its own outcomes through a mapper.
 */
interface ValidationScorecard
{
    /**
     * @param  CallOutcome[]  $outcomes
     */
    public function build(string $subject, array $outcomes, ?MetricBasis $basis = null): ValidationScore;
}
