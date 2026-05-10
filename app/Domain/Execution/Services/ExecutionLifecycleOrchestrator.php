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

final class ExecutionLifecycleOrchestrator
{
    public function __construct(
        private readonly ExecutionMetricsCalculator $metricsCalculator,
        private readonly BehavioralSignalDetector $signalDetector,
        private readonly GeneratedBehavioralSignalSynchronizer $signalSynchronizer,
        private readonly CreateDraftExecutionReviewAction $createDraftReview,
        private readonly StrategyExecutionRepository $executions,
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

        return $this->executions->update($execution, [
            'realized_pnl' => $netPnl,
            'realized_r' => $realizedR,
        ]);
    }
}
