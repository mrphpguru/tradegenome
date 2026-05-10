<?php

namespace App\Livewire\Workspace;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Livewire\Component;

class PlannedExecutionsPanel extends Component
{
    public function render()
    {
        return view('livewire.workspace.planned-executions-panel', [
            'executions' => StrategyExecution::query()
                ->with(['strategyVersion.strategy'])
                ->where('user_id', auth()->id())
                ->where('status', ExecutionStatus::Planned->value)
                ->orderByDesc('planned_at')
                ->limit(6)
                ->get(),
        ]);
    }
}
