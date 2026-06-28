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
     * @param  array<string,mixed>|null  $reset  a condition tree that resets the setup to step 0
     * @param  int|null  $timeoutBars  abandon the setup if it hasn't completed within N bars
     * @param  array<string,array<string,mixed>>  $glossary  defined terms (e.g. "rejection") → a
     *         condition tree over candle-geometry primitives; referenced from a step as {term:name}
     */
    public function __construct(
        public Direction $direction,
        public string $instrument,
        public string $timeframe,
        public array $indicators = [],
        public array $steps = [],
        public ?array $reset = null,
        public ?int $timeoutBars = null,
        public array $glossary = [],
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'direction' => $this->direction->value,
            'instrument' => $this->instrument,
            'timeframe' => $this->timeframe,
            'indicators' => $this->indicators,
            'steps' => array_map(fn (ProcessStep $s) => $s->toArray(), $this->steps),
            'reset' => $this->reset,
            'timeout_bars' => $this->timeoutBars,
            'glossary' => $this->glossary,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            direction: \App\Domain\Validation\Enums\Direction::from((string) $a['direction']),
            instrument: (string) $a['instrument'],
            timeframe: (string) $a['timeframe'],
            indicators: $a['indicators'] ?? [],
            steps: array_map(fn (array $s) => ProcessStep::fromArray($s), $a['steps'] ?? []),
            reset: $a['reset'] ?? null,
            timeoutBars: isset($a['timeout_bars']) ? (int) $a['timeout_bars'] : null,
            glossary: $a['glossary'] ?? [],
        );
    }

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
