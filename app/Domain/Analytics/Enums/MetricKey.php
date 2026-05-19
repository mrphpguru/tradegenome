<?php

namespace App\Domain\Analytics\Enums;

/**
 * Canonical identifier for every metric concept in the analytics layer.
 *
 * Two reasons it exists:
 *   1. It is the natural key for `analytics_snapshots.metric_key` (AN-2).
 *   2. It is the column key in CohortReport delta maps so renderers /
 *      tests can address metrics by name rather than by array index.
 *
 * Add cases only when a corresponding calculator exists. Renames are
 * breaking; new cases are not.
 */
enum MetricKey: string
{
    // Outcome metrics (computed from closed executions)
    case TradeCount         = 'trade_count';
    case WinRate            = 'win_rate';
    case Expectancy         = 'expectancy';
    case AverageR           = 'average_r';
    case MedianR            = 'median_r';
    case MaxDrawdown        = 'max_drawdown';
    case AverageHoldMinutes = 'average_hold_minutes';
    case MedianHoldMinutes  = 'median_hold_minutes';

    // Behavior-frequency metrics (counted per execution)
    case ScaleInFrequency      = 'scale_in_frequency';
    case PartialExitFrequency  = 'partial_exit_frequency';
    case StopHitFrequency      = 'stop_hit_frequency';
    case TargetHitFrequency    = 'target_hit_frequency';
    case HedgeUsageFrequency   = 'hedge_usage_frequency';

    // Cognition metrics (computed from execution_review_versions)
    case AverageDisciplineScore = 'average_discipline_score';

    // Workflow metrics (computed from workflow_events)
    case ReflectionLagMedianMinutes      = 'reflection_lag_median_minutes';
    case DecisionHesitationMedianSeconds = 'decision_hesitation_median_seconds';
    case ActionFailureRate               = 'action_failure_rate';
    case AbandonedWorkflowCount          = 'abandoned_workflow_count';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
