<?php

namespace App\Domain\Insights\Enums;

/**
 * Canonical identifier for every InsightCard type.
 *
 * Add cases only when a corresponding Card class exists. Renames are
 * breaking (cards are long-lived system interfaces); new cases are not.
 */
enum CardKey: string
{
    // Execution Review + Historical Replay surfaces (per-execution)
    case ExecutionVsHistory      = 'execution_vs_history';
    case HoldDurationVsHistory   = 'hold_duration_vs_history';
    case BehavioralSignalContext = 'behavioral_signal_context';

    // Strategy Pages surface (per-strategy, cross-version)
    case ExpectancyEvolution     = 'expectancy_evolution';
    case DisciplineEvolution     = 'discipline_evolution';
    case ScaleInBehaviorShift    = 'scale_in_behavior_shift';

    // Workflow Reflection surface (per-user, last 7 days, operational rhythm)
    case ReflectionRhythm        = 'reflection_rhythm';
    case EntryRhythm             = 'entry_rhythm';
    case FormErgonomics          = 'form_ergonomics';

    // Plan Adherence surface (per-user, last 30 days, discipline pulse)
    case PlanAdherence           = 'plan_adherence';
}
