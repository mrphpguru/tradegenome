<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Validation\DTOs\ValidationScore;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\ValueObjects\TradeResult;

/**
 * Rolls a subject's resolved outcomes into a ValidationScore — overall metrics plus the
 * per-regime split that is the product's point (Validation context). Derive-on-read;
 * implemented in V4.
 */
interface ValidationScorecard
{
    /**
     * @param  TradeResult[]  $results
     */
    public function build(string $subject, array $results, MetricBasis $basis): ValidationScore;
}
