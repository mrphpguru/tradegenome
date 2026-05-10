<?php

namespace App\Livewire\Workspace;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Livewire\Component;

class TraderWorkspace extends Component
{
    public function render()
    {
        $userId = auth()->id();

        return view('livewire.workspace.trader-workspace', [
            'activeCount' => StrategyExecution::query()
                ->where('user_id', $userId)
                ->where('status', ExecutionStatus::Open->value)
                ->count(),
            'plannedCount' => StrategyExecution::query()
                ->where('user_id', $userId)
                ->where('status', ExecutionStatus::Planned->value)
                ->count(),
            'needsReviewCount' => StrategyExecution::query()
                ->where('strategy_executions.user_id', $userId)
                ->where('strategy_executions.status', ExecutionStatus::Closed->value)
                ->leftJoin('execution_reviews', 'execution_reviews.strategy_execution_id', '=', 'strategy_executions.id')
                ->where(function ($query) {
                    $query->whereNull('execution_reviews.id')
                        ->orWhereNull('execution_reviews.current_version_id');
                })
                ->count(),
            'latestLesson' => ExecutionReviewVersion::query()
                ->whereHas('review', fn ($query) => $query->where('user_id', $userId))
                ->whereNotNull('lesson_learned')
                ->where('lesson_learned', '<>', '')
                ->latest('submitted_at')
                ->value('lesson_learned'),
        ]);
    }
}
