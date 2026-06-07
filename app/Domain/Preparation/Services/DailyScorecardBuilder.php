<?php

namespace App\Domain\Preparation\Services;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\DTOs\DailyScorecard;
use App\Domain\Preparation\DTOs\ScorecardDimension;
use App\Domain\Preparation\Models\DailyPreparation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Derives the daily process scorecard for one trading day. Read-only,
 * derive-on-read, no table. Every dimension is a process-completion ratio
 * over facts that already exist; the copy states counts, never judgement.
 *
 * Truncation, not rounding: a 2-of-3 dimension is 66, not 67.
 */
final class DailyScorecardBuilder
{
    public function build(int $userId, string $date, string $timezone, DailyPreparation $preparation): DailyScorecard
    {
        $preparation->loadMissing('tradePlans.scenarios');

        $dayStart = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $dayEnd = $dayStart->addDay();
        [$startUtc, $endUtc] = [$dayStart->utc(), $dayEnd->utc()];

        // Trades "put on" the day — opened or closed within it.
        $dayExecutions = StrategyExecution::query()
            ->where('user_id', $userId)
            ->where(function ($q) use ($startUtc, $endUtc) {
                $q->whereBetween('opened_at', [$startUtc, $endUtc])
                    ->orWhereBetween('closed_at', [$startUtc, $endUtc]);
            })
            ->with(['executionReview', 'journalEntry', 'checklist'])
            ->get();

        $closedToday = $dayExecutions->filter(
            fn (StrategyExecution $e) => $e->status === ExecutionStatus::Closed
                && $e->closed_at !== null
                && CarbonImmutable::parse($e->closed_at, 'UTC')->gte($startUtc)
                && CarbonImmutable::parse($e->closed_at, 'UTC')->lt($endUtc),
        )->values();

        $dimensions = [
            $this->preparation($preparation),
            $this->readiness($dayExecutions),
            $this->planLinkage($dayExecutions),
            $this->riskPlan($dayExecutions),
            $this->planAdherence($closedToday),
            $this->reflection($closedToday),
        ];

        $applicable = array_values(array_filter(
            $dimensions,
            fn (ScorecardDimension $d) => $d->isApplicable(),
        ));

        $overall = $applicable === []
            ? null
            : (int) floor(array_sum(array_map(fn (ScorecardDimension $d) => $d->score, $applicable)) / count($applicable));

        return new DailyScorecard(
            overall: $overall,
            dimensions: $dimensions,
            applicableCount: count($applicable),
        );
    }

    private function preparation(DailyPreparation $prep): ScorecardDimension
    {
        $checks = [
            $prep->market_bias !== null,
            $prep->tradePlans->isNotEmpty(),
            $prep->tradePlans->contains(fn ($plan) => $plan->scenarios->isNotEmpty()),
        ];
        $done = count(array_filter($checks));

        return new ScorecardDimension(
            key: 'preparation',
            label: 'Preparation',
            score: $this->pct($done, count($checks)),
            detail: "{$done} of 3 prep elements captured (bias, plan, scenario)",
        );
    }

    /**
     * Average pre-trade readiness across the day's checklisted trades.
     * N/A when none carried a checklist.
     *
     * @param Collection<int, StrategyExecution> $dayExecutions
     */
    private function readiness(Collection $dayExecutions): ScorecardDimension
    {
        $checklisted = $dayExecutions->filter(fn (StrategyExecution $e) => $e->checklist !== null)->values();

        if ($checklisted->isEmpty()) {
            return $this->notApplicable('readiness', 'Readiness', 'No pre-trade checklist on this day');
        }

        $average = (int) floor(
            $checklisted->sum(fn (StrategyExecution $e) => $e->checklist->readiness()) / $checklisted->count(),
        );

        return new ScorecardDimension(
            key: 'readiness',
            label: 'Readiness',
            score: $average,
            detail: "Average pre-trade readiness across {$checklisted->count()} checklisted trades",
        );
    }

    /**
     * @param Collection<int, StrategyExecution> $dayExecutions
     */
    private function planLinkage(Collection $dayExecutions): ScorecardDimension
    {
        $total = $dayExecutions->count();
        if ($total === 0) {
            return $this->notApplicable('plan_linkage', 'Plan linkage', 'No trades put on this day');
        }

        $linked = $dayExecutions->filter(fn (StrategyExecution $e) => $e->trade_plan_id !== null)->count();

        return new ScorecardDimension(
            key: 'plan_linkage',
            label: 'Plan linkage',
            score: $this->pct($linked, $total),
            detail: "{$linked} of {$total} trades taken against a written plan",
        );
    }

    /**
     * @param Collection<int, StrategyExecution> $dayExecutions
     */
    private function riskPlan(Collection $dayExecutions): ScorecardDimension
    {
        $total = $dayExecutions->count();
        if ($total === 0) {
            return $this->notApplicable('risk_plan', 'Risk plan', 'No trades put on this day');
        }

        $withStop = $dayExecutions->filter(fn (StrategyExecution $e) => $e->planned_stop !== null)->count();

        return new ScorecardDimension(
            key: 'risk_plan',
            label: 'Risk plan',
            score: $this->pct($withStop, $total),
            detail: "{$withStop} of {$total} trades had a defined stop",
        );
    }

    /**
     * @param Collection<int, StrategyExecution> $closedToday
     */
    private function planAdherence(Collection $closedToday): ScorecardDimension
    {
        $reviewed = $closedToday->filter(
            fn (StrategyExecution $e) => $e->executionReview !== null
                && $e->executionReview->current_version_id !== null,
        )->values();

        if ($reviewed->isEmpty()) {
            return $this->notApplicable('plan_adherence', 'Plan adherence', 'No reviewed trades on this day');
        }

        $followed = $reviewed->filter(
            fn (StrategyExecution $e) => $e->executionReview->currentVersion?->followed_plan?->value === 'yes',
        )->count();

        return new ScorecardDimension(
            key: 'plan_adherence',
            label: 'Plan adherence',
            score: $this->pct($followed, $reviewed->count()),
            detail: "{$followed} of {$reviewed->count()} reviewed trades marked plan followed",
        );
    }

    /**
     * @param Collection<int, StrategyExecution> $closedToday
     */
    private function reflection(Collection $closedToday): ScorecardDimension
    {
        $total = $closedToday->count();
        if ($total === 0) {
            return $this->notApplicable('reflection', 'Reflection', 'No closed trades on this day');
        }

        $reflected = $closedToday->filter(function (StrategyExecution $e) {
            $reviewed = $e->executionReview !== null && $e->executionReview->current_version_id !== null;
            $journaled = $e->journalEntry !== null;

            return $reviewed || $journaled;
        })->count();

        return new ScorecardDimension(
            key: 'reflection',
            label: 'Reflection',
            score: $this->pct($reflected, $total),
            detail: "{$reflected} of {$total} closed trades have a review or journal",
        );
    }

    private function notApplicable(string $key, string $label, string $detail): ScorecardDimension
    {
        return new ScorecardDimension($key, $label, null, $detail);
    }

    private function pct(int $done, int $of): int
    {
        if ($of <= 0) {
            return 0;
        }

        return (int) floor($done * 100 / $of);
    }
}
