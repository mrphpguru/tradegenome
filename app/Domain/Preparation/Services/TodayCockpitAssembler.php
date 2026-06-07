<?php

namespace App\Domain\Preparation\Services;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\DTOs\TodayCockpitData;
use App\Domain\Review\Models\ExecutionReviewVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Assembles the Today cockpit view model. This is the one place the four
 * "moments" of the daily loop are stitched together from their separate
 * bounded contexts. It reads only — every write goes through
 * PreparationService and the existing Execution lifecycle.
 */
final class TodayCockpitAssembler
{
    /** Trailing window (days) for the descriptive process snapshot + plan intel. */
    private const TRAILING_DAYS = 90;

    public function __construct(
        private readonly PreparationService $preparation,
        private readonly \App\Domain\Preparation\Repositories\Contracts\PreparationRepository $repository,
        private readonly AnalyticsService $analytics,
        private readonly DailyScorecardBuilder $scorecard,
    ) {
    }

    public function assemble(int $userId, string $tradingDate, string $timezone): TodayCockpitData
    {
        $prep = $this->preparation->findOrStartForDate($userId, $tradingDate);
        $prep = $this->repository->withTree($prep);
        $plans = $prep->tradePlans;

        $dayStart = CarbonImmutable::parse($tradingDate, $timezone)->startOfDay();
        $dayEnd = $dayStart->addDay();

        $closedToday = StrategyExecution::query()
            ->where('user_id', $userId)
            ->where('status', ExecutionStatus::Closed->value)
            ->whereBetween('closed_at', [$dayStart->utc(), $dayEnd->utc()])
            ->with(['strategyVersion.strategy', 'executionReview', 'journalEntry', 'aiInsights'])
            ->orderBy('closed_at')
            ->get();

        $openExecutions = StrategyExecution::query()
            ->where('user_id', $userId)
            ->where('status', ExecutionStatus::Open->value)
            ->with(['strategyVersion.strategy', 'tradePlan'])
            ->orderBy('opened_at')
            ->get();

        $plannedExecutions = StrategyExecution::query()
            ->where('user_id', $userId)
            ->where('status', ExecutionStatus::Planned->value)
            ->with(['strategyVersion.strategy', 'tradePlan'])
            ->orderBy('planned_at')
            ->get();

        $dayRealizedPnl = (float) $closedToday->sum(fn ($e) => (float) $e->realized_pnl);

        $needsReviewCount = $closedToday
            ->filter(fn ($e) => $e->executionReview === null || $e->executionReview->current_version_id === null)
            ->count();

        return new TodayCockpitData(
            tradingDate:       $tradingDate,
            preparation:       $prep,
            plans:             $plans,
            openExecutions:    $openExecutions,
            plannedExecutions: $plannedExecutions,
            closedToday:       $closedToday,
            dayRealizedPnl:    $dayRealizedPnl,
            needsReviewCount:  $needsReviewCount,
            latestLesson:      $this->latestLesson($userId),
            trailing:          $this->trailingSnapshot($userId, $timezone),
            planIntel:         $this->planIntel($userId, $plans, $timezone),
            scorecard:         $this->scorecard->build($userId, $tradingDate, $timezone, $prep),
        );
    }

    private function latestLesson(int $userId): ?string
    {
        return ExecutionReviewVersion::query()
            ->whereHas('review', fn ($q) => $q->where('user_id', $userId))
            ->whereNotNull('lesson_learned')
            ->where('lesson_learned', '<>', '')
            ->latest('submitted_at')
            ->value('lesson_learned');
    }

    private function trailingSnapshot(int $userId, string $timezone): \App\Domain\Analytics\DTOs\OutcomeBaselineResult
    {
        return $this->analytics->outcomeBaseline(
            $this->trailingPeriod($timezone),
            new Scope(userId: $userId),
        );
    }

    /**
     * Pre-trade intelligence: for each plan that names a strategy, the
     * trader's own trailing outcome baseline for that strategy. Descriptive,
     * derive-on-read, honours the analytics invariants. Null when the plan
     * has no strategy linked.
     *
     * @param  Collection<int, \App\Domain\Preparation\Models\TradePlan>  $plans
     * @return array<int, \App\Domain\Analytics\DTOs\OutcomeBaselineResult|null>
     */
    private function planIntel(int $userId, Collection $plans, string $timezone): array
    {
        $period = $this->trailingPeriod($timezone);
        $intel = [];

        foreach ($plans as $plan) {
            $strategyId = $plan->strategyVersion?->strategy_id;
            $intel[$plan->id] = $strategyId === null
                ? null
                : $this->analytics->outcomeBaseline(
                    $period,
                    new Scope(userId: $userId, strategyId: $strategyId),
                );
        }

        return $intel;
    }

    private function trailingPeriod(string $timezone): Period
    {
        $end = CarbonImmutable::now($timezone);
        $start = $end->subDays(self::TRAILING_DAYS);

        return new Period(
            start:       $start,
            end:         $end,
            granularity: PeriodGranularity::Custom,
            label:       "Trailing ".self::TRAILING_DAYS." days",
        );
    }
}
