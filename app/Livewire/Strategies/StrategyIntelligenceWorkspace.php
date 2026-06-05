<?php

namespace App\Livewire\Strategies;

use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Analytics\Support\PeriodFactory;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Strategy\Models\Strategy;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Locked;
use Livewire\Component;

class StrategyIntelligenceWorkspace extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public int $strategyId;

    public string $selectedPeriod = 'month';

    private const VALID_PERIODS = ['today', 'week', 'month', 'quarter', 'year'];

    public function mount(Strategy $strategy): void
    {
        $this->authorize('view', $strategy);
        $this->strategyId = $strategy->id;
    }

    public function selectPeriod(string $period): void
    {
        if (in_array($period, self::VALID_PERIODS, true)) {
            $this->selectedPeriod = $period;
        }
    }

    public function render(
        AnalyticsService $analytics,
        StrategyExecutionRepository $executionRepo,
        PeriodFactory $periodFactory,
    ) {
        $strategy = Strategy::query()
            ->where('id', $this->strategyId)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $strategy->load('versions');

        $timezone = auth()->user()->timezone ?? 'Asia/Kolkata';

        $period = match ($this->selectedPeriod) {
            'today'   => $periodFactory->today($timezone),
            'week'    => $periodFactory->thisWeek($timezone),
            'quarter' => $periodFactory->thisQuarter($timezone),
            'year'    => $periodFactory->lastNDays(365, $timezone),
            default   => $periodFactory->thisMonth($timezone),
        };

        $scope = new Scope(
            userId:     auth()->id(),
            strategyId: $this->strategyId,
        );

        $health           = $analytics->outcomeBaseline($period, $scope);
        $signalReport     = $analytics->signalCorrelation($period, $scope);
        $operationalState = $executionRepo->operationalStateForStrategy($this->strategyId);
        $recentTrades     = $executionRepo->recentForStrategy($this->strategyId, 10);

        $periodPnlRow = StrategyExecution::query()
            ->join('strategy_versions', 'strategy_executions.strategy_version_id', '=', 'strategy_versions.id')
            ->where('strategy_versions.strategy_id', $this->strategyId)
            ->where('strategy_executions.status', 'closed')
            ->whereBetween('strategy_executions.closed_at', [
                $period->start->toDateTimeString(),
                $period->end->toDateTimeString(),
            ])
            ->selectRaw('COALESCE(SUM(strategy_executions.realized_pnl), 0) AS period_pnl')
            ->first();

        $periodPnl = (string) ($periodPnlRow->period_pnl ?? '0');

        $recentReviews = ExecutionReview::query()
            ->whereHas('execution.strategyVersion', fn ($q) => $q->where('strategy_id', $this->strategyId))
            ->whereIn('status', [ExecutionReviewStatus::Submitted->value, ExecutionReviewStatus::Revised->value])
            ->with(['execution', 'currentVersion'])
            ->orderByDesc('last_submitted_at')
            ->limit(3)
            ->get();

        $activeVersion = $strategy->versions->firstWhere('is_active', true);

        return view('livewire.strategies.strategy-intelligence-workspace', [
            'strategy'         => $strategy,
            'activeVersion'    => $activeVersion,
            'period'           => $period,
            'health'           => $health,
            'signalReport'     => $signalReport,
            'operationalState' => $operationalState,
            'periodPnl'        => $periodPnl,
            'recentTrades'     => $recentTrades,
            'recentReviews'    => $recentReviews,
        ]);
    }
}
