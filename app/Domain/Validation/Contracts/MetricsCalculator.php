<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Validation\DTOs\ValidationMetrics;
use App\Domain\Validation\Enums\MetricBasis;
use App\Domain\Validation\ValueObjects\TradeResult;

/**
 * Reduces a set of resolved outcomes into headline metrics (Validation context):
 * win rate, expectancy, profit factor, etc., in the given basis. Mode-agnostic — both
 * Mode-A trades and Mode-B scored calls arrive as TradeResult[]. Implemented in V4.
 */
interface MetricsCalculator
{
    /**
     * @param  TradeResult[]  $results
     */
    public function calculate(array $results, MetricBasis $basis): ValidationMetrics;
}
