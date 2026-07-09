<?php

namespace App\Domain\Validation\Library\Capability;

use App\Domain\Validation\Library\DTOs\CapabilityVerdict;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use Throwable;

/**
 * Capability provider for sequential/discretionary strategies expressed as a StrategyProcess
 * (docs/strategy-lab/strategy-factory/12 §4). Codifies the validity checks StrategyBuilder::save()
 * performs: a parseable process with exactly one EnterWhen trigger, an Exit, and every glossary
 * reference resolving to a defined term. Pure — the state-machine evaluator runs it downstream.
 */
final class SequentialProcessCapabilityProvider implements CapabilityProvider
{
    public function family(): ExecutionFamily
    {
        return ExecutionFamily::SequentialProcess;
    }

    public function evaluate(StrategyDefinition $strategy): CapabilityVerdict
    {
        if (empty($strategy->process_json)) {
            return CapabilityVerdict::no('This strategy has no process defined.');
        }

        try {
            $process = StrategyProcess::fromArray($strategy->process_json);
        } catch (Throwable) {
            return CapabilityVerdict::no('The strategy process is malformed.');
        }

        if (count($process->stepsOfKind(StepKind::EnterWhen)) !== 1) {
            return CapabilityVerdict::no('A strategy needs exactly one "When → Enter" step.');
        }

        if ($process->stepsOfKind(StepKind::Exit) === []) {
            return CapabilityVerdict::no('A strategy needs an exit (stop / target / signal).');
        }

        if (($missing = $this->unresolvedTerm($process)) !== null) {
            return CapabilityVerdict::no("References an undefined glossary term '{$missing}'.");
        }

        return CapabilityVerdict::ok();
    }

    /** The first `{term:name}` referenced in any step that is not defined in the glossary, or null. */
    private function unresolvedTerm(StrategyProcess $process): ?string
    {
        foreach ($process->steps as $step) {
            foreach ($this->termsIn($step->condition ?? []) as $term) {
                if (! array_key_exists($term, $process->glossary)) {
                    return $term;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $node
     * @return string[]
     */
    private function termsIn(array $node): array
    {
        $terms = [];
        foreach (['all', 'any'] as $group) {
            foreach ($node[$group] ?? [] as $child) {
                if (is_array($child) && isset($child['term'])) {
                    $terms[] = (string) $child['term'];
                } elseif (is_array($child)) {
                    $terms = array_merge($terms, $this->termsIn($child));
                }
            }
        }

        return $terms;
    }
}
