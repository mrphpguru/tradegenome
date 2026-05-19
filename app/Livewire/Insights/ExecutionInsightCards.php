<?php

namespace App\Livewire\Insights;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Insights\Services\InsightService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * AN-2 Execution Review insight surface.
 *
 * Mounted on the execution review form, above the structured questions.
 * Renders the trader-facing contextual cards for one closed execution.
 *
 * Pure derive-on-read: every render asks InsightService for fresh cards.
 * No caching, no snapshots.
 */
class ExecutionInsightCards extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $executionId;

    public function mount(StrategyExecution $execution): void
    {
        $this->authorize('view', $execution);
        $this->executionId = $execution->id;
    }

    public function render(
        StrategyExecutionRepository $repo,
        InsightService $insights,
    ) {
        $execution = $repo->findForUser($this->executionId, auth()->id());
        abort_if($execution === null, 404);

        // Insights only make sense for closed executions; for any other
        // status, render nothing rather than confusing the trader.
        if ($execution->status !== ExecutionStatus::Closed) {
            return view('livewire.insights.execution-insight-cards', [
                'cards' => [],
            ]);
        }

        $execution->load([
            'strategyVersion',
            'behavioralSignals',
        ]);

        return view('livewire.insights.execution-insight-cards', [
            'cards' => $insights->forExecutionReview($execution),
        ]);
    }
}
