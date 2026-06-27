<?php

namespace App\Domain\Validation\Process\Enums;

/**
 * The verbs of the Strategy Builder grammar (docs/strategy-lab/STRATEGY_BUILDER.md §4). A strategy
 * is an ordered sequence of these. Context is the process header (instrument/timeframe/indicators
 * + direction), not a step.
 *
 * Phase 1 compiles EnterWhen + Exit (the systematic, 1-state case). WaitFor + Mark are sequential
 * states that require the Phase-2 state-machine evaluator; the compiler rejects them for now.
 */
enum StepKind: string
{
    case WaitFor = 'wait_for';     // a guard that must hold before the sequence advances
    case Mark = 'mark';            // name a bar (anchor) when a condition fires
    case EnterWhen = 'enter_when'; // the trigger → open the position
    case Exit = 'exit';            // signal / stop / target / time

    public function isSequential(): bool
    {
        return $this === self::WaitFor || $this === self::Mark;
    }
}
