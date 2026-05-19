<?php

namespace App\Domain\Execution\Services;

use App\Domain\Behavior\Services\BehavioralSignalDetector;
use App\Domain\Behavior\Services\GeneratedBehavioralSignalSynchronizer;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Support\PnlCalculator;
use App\Domain\Review\Actions\CreateDraftExecutionReviewAction;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;

final class ExecutionLifecycleOrchestrator
{
    public function __construct(
        private readonly ExecutionMetricsCalculator $metricsCalculator,
        private readonly BehavioralSignalDetector $signalDetector,
        private readonly GeneratedBehavioralSignalSynchronizer $signalSynchronizer,
        private readonly CreateDraftExecutionReviewAction $createDraftReview,
        private readonly StrategyExecutionRepository $executions,
        private readonly WorkflowEventRecorder $events,
    ) {
    }

    public function replay(StrategyExecution $execution): StrategyExecution
    {
        $execution = $execution->refresh();
        $legs = $execution->legs()->get();

        if ($legs->isEmpty()) {
            return $execution;
        }

        $metrics = $this->metricsCalculator->calculateFromLegs($legs, $execution->direction);

        if ($execution->status === ExecutionStatus::Closed) {
            $execution = $this->persistClosedMetrics($execution, $metrics->netPnl);
        }

        $signals = $this->signalDetector->detectForExecution($execution, $metrics, $legs);
        $this->signalSynchronizer->syncForExecution($execution, $signals);

        if ($execution->status === ExecutionStatus::Closed) {
            ($this->createDraftReview)($execution);
        }

        return $execution->refresh();
    }

    private function persistClosedMetrics(StrategyExecution $execution, string $netPnl): StrategyExecution
    {
        $realizedR = PnlCalculator::rMultiple(
            plannedQuantity: $execution->planned_quantity !== null ? (string) $execution->planned_quantity : null,
            plannedEntry: $execution->planned_entry !== null ? (string) $execution->planned_entry : null,
            plannedStop: $execution->planned_stop !== null ? (string) $execution->planned_stop : null,
            realizedPnl: $netPnl,
        );

        $currentPnl = $execution->realized_pnl !== null ? (string) $execution->realized_pnl : null;
        $currentR = $execution->realized_r !== null ? (string) $execution->realized_r : null;

        if ($currentPnl === $netPnl && $currentR === $realizedR) {
            return $execution;
        }

        $updated = $this->executions->update($execution, [
            'realized_pnl' => $netPnl,
            'realized_r' => $realizedR,
        ]);

        // Only audit RETROACTIVE mutations. The first time an execution
        // closes, currentPnl is null and we're materializing the canonical
        // outcome — not changing a previously-believed number. Firing the
        // event in that case would drown the signal in noise.
        if ($currentPnl !== null) {
            $this->events->record(
                'execution.replay_mutated',
                $execution->user_id,
                $execution,
                [
                    'previous_pnl' => $currentPnl,
                    'new_pnl'      => $netPnl,
                    'previous_r'   => $currentR,
                    'new_r'        => $realizedR,
                ],
            );
        }

        return $updated;
    }
}
