<?php

namespace App\Livewire\Workspace;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Metrics\Services\ExecutionMetricsCalculator;
use App\Domain\Execution\Models\StrategyExecution;
use Livewire\Component;

class ActiveExecutionsPanel extends Component
{
    public function render(ExecutionMetricsCalculator $metricsCalculator)
    {
        $executions = StrategyExecution::query()
            ->with(['strategyVersion.strategy', 'legs'])
            ->where('user_id', auth()->id())
            ->where('status', ExecutionStatus::Open->value)
            ->orderByDesc('opened_at')
            ->limit(6)
            ->get();

        $metricsByExecution = [];
        foreach ($executions as $execution) {
            $metricsByExecution[$execution->id] = $metricsCalculator->calculateFromLegs(
                $execution->legs,
                $execution->direction,
            );
        }

        return view('livewire.workspace.active-executions-panel', [
            'executions' => $executions,
            'metricsByExecution' => $metricsByExecution,
        ]);
    }
}
