<?php

namespace App\Domain\Validation\Enums;

/**
 * The Strategy Fingerprint (Step 6.5): what the trader predicts will be the reason if the
 * strategy bleeds — captured before any evidence, while honest. Later compared against the
 * actual cause, exposing the gap between how a trader explains failure and why strategies
 * really fail (behavioral gold for Pillar 1).
 */
enum PredictedFailure: string
{
    case RegimeChanged = 'regime_changed';
    case CostsTooHigh = 'costs_too_high';
    case FrequencyTooHigh = 'frequency_too_high';
    case FrequencyTooLow = 'frequency_too_low';
    case StopsTooTight = 'stops_too_tight';
    case StopsTooWide = 'stops_too_wide';
    case TrendDisappeared = 'trend_disappeared';
    case OiBehaviorChanged = 'oi_behavior_changed';
    case VolatilityCollapsed = 'volatility_collapsed';
    case VolatilityExpanded = 'volatility_expanded';
    case ExecutionProblem = 'execution_problem';
    case Unknown = 'unknown';

    public function label(): string
    {
        return $this === self::Unknown
            ? "I don't know"
            : ucfirst(str_replace('_', ' ', $this->value));
    }
}
