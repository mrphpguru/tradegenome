<?php

namespace App\Domain\Behavior\Services;

use App\Domain\Behavior\DTOs\DetectedBehavioralSignal;
use App\Domain\Behavior\Services\Rules\AveragedLoserRule;
use App\Domain\Behavior\Services\Rules\MechanicalSignalRule;
use App\Domain\Behavior\Services\Rules\OversizedPositionRule;
use App\Domain\Behavior\Services\Rules\PartialProfitTakenRule;
use App\Domain\Behavior\Services\Rules\ScaledWinnerRule;
use App\Domain\Execution\Metrics\DTOs\ExecutionMetrics;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonInterface;

final class BehavioralSignalDetector
{
    /**
     * @param list<MechanicalSignalRule>|null $rules
     */
    public function __construct(
        private readonly ?array $rules = null,
    ) {
    }

    /**
     * @return list<DetectedBehavioralSignal>
     */
    public function detectForExecution(
        StrategyExecution $execution,
        ExecutionMetrics $metrics,
        iterable $legs,
    ): array {
        $context = new SignalDetectionContext(
            execution: $execution,
            metrics: $metrics,
            legs: $this->orderedLegs($legs),
        );

        $signals = [];
        foreach ($this->rules() as $rule) {
            array_push($signals, ...$rule->detect($context));
        }

        return $signals;
    }

    /**
     * @return list<MechanicalSignalRule>
     */
    private function rules(): array
    {
        return $this->rules ?? [
            new PartialProfitTakenRule(),
            new OversizedPositionRule(),
            new AveragedLoserRule(),
            new ScaledWinnerRule(),
        ];
    }

    /**
     * @return list<object>
     */
    private function orderedLegs(iterable $legs): array
    {
        $ordered = is_array($legs) ? array_values($legs) : array_values(iterator_to_array($legs));

        usort($ordered, function (object $left, object $right): int {
            $leftTime = $this->timestamp($left->executed_at ?? null);
            $rightTime = $this->timestamp($right->executed_at ?? null);

            if ($leftTime !== $rightTime) {
                return $leftTime <=> $rightTime;
            }

            return ((int) ($left->id ?? 0)) <=> ((int) ($right->id ?? 0));
        });

        return $ordered;
    }

    private function timestamp(mixed $value): int
    {
        return $value instanceof CarbonInterface ? $value->getTimestamp() : 0;
    }
}
