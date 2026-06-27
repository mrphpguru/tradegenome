<?php

namespace App\Domain\Validation\Process\DTOs;

use App\Domain\Validation\Enums\Direction;

/**
 * The canonical model of a strategy (docs/strategy-lab/STRATEGY_BUILDER.md §3): a guarded state
 * machine over bars — the Context header (instrument / timeframe / indicators / direction) plus
 * an ordered list of Steps. This is the intended *source of truth* a trader edits; the DSL ruleset
 * is a compiled artifact (ProcessCompiler). A systematic strategy is the degenerate 1-trigger case
 * (a single EnterWhen + an Exit), which is exactly what today's engine already runs.
 */
final readonly class StrategyProcess
{
    /**
     * @param  array<int,array{name:string,fn:string,input?:string,period?:int}>  $indicators
     * @param  ProcessStep[]  $steps
     */
    public function __construct(
        public Direction $direction,
        public string $instrument,
        public string $timeframe,
        public array $indicators = [],
        public array $steps = [],
    ) {}

    /** @return ProcessStep[] */
    public function stepsOfKind(\App\Domain\Validation\Process\Enums\StepKind $kind): array
    {
        return array_values(array_filter($this->steps, fn (ProcessStep $s) => $s->kind === $kind));
    }

    public function hasSequentialSteps(): bool
    {
        foreach ($this->steps as $step) {
            if ($step->kind->isSequential()) {
                return true;
            }
        }

        return false;
    }
}
