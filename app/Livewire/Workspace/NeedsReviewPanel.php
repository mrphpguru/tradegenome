<?php

namespace App\Livewire\Workspace;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Livewire\Component;

class NeedsReviewPanel extends Component
{
    public function render()
    {
        return view('livewire.workspace.needs-review-panel', [
            'executions' => StrategyExecution::query()
                ->with(['strategyVersion.strategy', 'executionReview'])
                ->where('strategy_executions.user_id', auth()->id())
                ->where('strategy_executions.status', ExecutionStatus::Closed->value)
                ->leftJoin('execution_reviews', 'execution_reviews.strategy_execution_id', '=', 'strategy_executions.id')
                ->where(function ($query) {
                    $query->whereNull('execution_reviews.id')
                        ->orWhereNull('execution_reviews.current_version_id');
                })
                ->select('strategy_executions.*')
                ->orderByDesc('strategy_executions.closed_at')
                ->limit(6)
                ->get(),
        ]);
    }
}
