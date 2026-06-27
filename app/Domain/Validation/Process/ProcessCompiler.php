<?php

namespace App\Domain\Validation\Process;

use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use App\Domain\Validation\Process\Exceptions\ProcessNotYetCompilableException;

/**
 * Compiles a StrategyProcess (the canonical state-machine model) into the existing ruleset DSL
 * (docs/strategy-lab/STRATEGY_BUILDER.md §6, Phase 1). For a systematic strategy — one EnterWhen
 * trigger + an Exit — the compilation is exact and the resulting ruleset is byte-identical to the
 * hand-written one, so the existing StrategyEvaluator backtests it unchanged. This proves the
 * "1-state machine = today's engine" claim and that the Process layer is a faithful superset.
 *
 * Sequential constructs (WaitFor / Mark / anchors) are rejected with a clear, explicit error —
 * they need the Phase-2 state-machine evaluator, not a lossy approximation here.
 *
 * @return array<string,mixed>
 */
final class ProcessCompiler
{
    /** @return array<string,mixed> the strategy_definitions.ruleset DSL */
    public function compile(StrategyProcess $process): array
    {
        if ($process->hasSequentialSteps()) {
            throw new ProcessNotYetCompilableException(
                'This strategy waits for a sequence of conditions (wait/mark steps). The sequential '.
                'evaluator ships in Phase 2 — only single-trigger (systematic) strategies compile today.'
            );
        }

        $triggers = $process->stepsOfKind(StepKind::EnterWhen);
        if (count($triggers) !== 1) {
            throw new ProcessNotYetCompilableException(
                'A compilable strategy needs exactly one entry trigger (EnterWhen); found '.count($triggers).'.'
            );
        }
        if ($triggers[0]->condition === null || $triggers[0]->condition === []) {
            throw new ProcessNotYetCompilableException('The entry trigger has no condition.');
        }

        $ruleset = [
            'direction' => $process->direction->value,
        ];

        $indicators = $this->indicators($process);
        if ($indicators !== []) {
            $ruleset['indicators'] = $indicators;
        }

        $ruleset['entry'] = $triggers[0]->condition;

        $exit = $this->exit($process);
        if ($exit !== []) {
            $ruleset['exit'] = $exit;
        }

        return $ruleset;
    }

    /** @return array<string,array{fn:string,input:string,period?:int}> */
    private function indicators(StrategyProcess $process): array
    {
        $out = [];
        foreach ($process->indicators as $spec) {
            $def = [
                'fn' => (string) $spec['fn'],
                'input' => (string) ($spec['input'] ?? 'close'),
            ];
            if (isset($spec['period'])) {
                $def['period'] = (int) $spec['period'];
            }
            $out[(string) $spec['name']] = $def;
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function exit(StrategyProcess $process): array
    {
        $exit = [];
        foreach ($process->stepsOfKind(StepKind::Exit) as $step) {
            if ($step->risk !== null) {
                $exit = array_merge($exit, $step->risk); // stop / target / time
            }
            if ($step->condition !== null && $step->condition !== []) {
                $exit['signal'] = $step->condition;
            }
        }

        return $exit;
    }
}
