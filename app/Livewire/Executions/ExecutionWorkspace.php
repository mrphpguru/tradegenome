<?php

namespace App\Livewire\Executions;

use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Insights\Services\InsightService;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Execution Workspace — the trader's operating cockpit for one StrategyExecution.
 *
 * Phase UX-1C: the action drawer state was removed. Active executions now render an
 * always-visible ExecutionActionTicket instead. This component simply assembles the
 * read-only view payload — all mutations live in dedicated child Livewire forms.
 */
class ExecutionWorkspace extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    /** Whether the lower-frequency Add Linked / Hedge inline panel is expanded. */
    public bool $linkedExpanded = false;

    public function mount(StrategyExecution $execution, WorkflowEventRecorder $events): void
    {
        $this->authorize('view', $execution);
        $this->executionId = $execution->id;

        $events->record('workspace.viewed', $execution->user_id, $execution, [
            'status' => $execution->status->value,
        ]);
    }

    public function toggleLinked(): void
    {
        $this->linkedExpanded = ! $this->linkedExpanded;
    }

    public function render(
        StrategyExecutionRepository $repo,
        ExecutionMetricsCalculator $metricsCalculator,
        EvidenceRepository $evidenceRepo,
        InsightService $insights,
    ) {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);

        $execution->load([
            'legs',
            'strategyVersion.strategy',
            'journalEntry',
            'executionGroup.executions',
            'executionReview.currentVersion',
            'behavioralSignals',
        ]);

        $metrics = $metricsCalculator->calculateFromLegs($execution->legs, $execution->direction);

        $signals = $execution->behavioralSignals
            ->sortByDesc(fn (BehavioralSignal $s) => $s->detected_at?->getTimestamp() ?? 0)
            ->values();

        $evidence = $evidenceRepo->forExecution($execution->id, auth()->id());

        // AN-2 step 8: timeline-contextual replay insights. Only computed for
        // closed executions — there's no baseline-vs-self comparison while a
        // trade is still active.
        $insightCards = $execution->status === ExecutionStatus::Closed
            ? $insights->forExecutionReview($execution)
            : [];

        return view('livewire.executions.execution-workspace', [
            'execution'        => $execution,
            'metrics'          => $metrics,
            'signals'          => $signals,
            'evidence'         => $evidence,
            'insightCards'     => $insightCards,
            'latestLesson'     => $this->latestLessonFor($execution),
            'openQuantityHint' => $this->formatQty($metrics->openQuantity),
            'isActive'         => $execution->status === ExecutionStatus::Open,
            'isPlanned'        => $execution->status === ExecutionStatus::Planned,
            'isClosed'         => $execution->status === ExecutionStatus::Closed,
            'isCancelled'      => $execution->status === ExecutionStatus::Cancelled,
            'isAbandoned'      => $execution->status === ExecutionStatus::Abandoned,
        ]);
    }

    private function latestLessonFor(StrategyExecution $execution): ?ExecutionReviewVersion
    {
        return $execution->executionReview?->currentVersion;
    }

    private function formatQty(string $value): string
    {
        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }
}
