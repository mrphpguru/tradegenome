<?php

namespace App\Livewire\Dashboard;

use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Support\PnlCalculator;
use Livewire\Component;

class DashboardOverview extends Component
{
    public function render(StrategyExecutionRepository $executions)
    {
        $userId = auth()->id();
        $env    = ExecutionEnvironment::Live;
        $stats  = $executions->aggregatesForUser($userId, $env);

        $resolvedClosed = max(0, $stats['winners'] + $stats['losers']);
        $winRate        = $resolvedClosed > 0
            ? round(($stats['winners'] / $resolvedClosed) * 100, 1)
            : null;

        $isPnlWin  = PnlCalculator::isWin($stats['total_pnl']);
        $isPnlLoss = PnlCalculator::isLoss($stats['total_pnl']);

        return view('livewire.dashboard.dashboard-overview', [
            'stats'          => $stats,
            'winRate'        => $winRate,
            'resolvedClosed' => $resolvedClosed,
            'pnlTone'        => $isPnlWin ? 'long' : ($isPnlLoss ? 'short' : 'default'),
            'pnlSign'        => $isPnlWin ? '+' : '',
            'recentExecutions' => $executions->recentForUser($userId, 5, $env),
        ]);
    }
}
