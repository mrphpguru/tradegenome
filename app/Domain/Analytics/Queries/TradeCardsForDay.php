<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\CalendarDayTradeCard;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds the per-trade-idea card rows for a single trading day in
 * the user's timezone. Closed StrategyExecutions are bucketed:
 *
 *   - If they share an `execution_group_id`, they form one card
 *     labelled with `ExecutionGroup.label` and rendered as a
 *     multi-leg trade.
 *   - If `execution_group_id` is null, each execution becomes its
 *     own single-leg card labelled `{SYMBOL} {direction}`.
 *
 * P&L and avg R are rolled up across that day's legs only — a group
 * whose legs span multiple days appears partially on each day. The
 * full-structure view lives in GroupDetailView (drilldown), not
 * here.
 *
 * Cards are returned in chronological order by the group's earliest
 * `closed_at` on this day.
 */
final class TradeCardsForDay
{
    /**
     * @return array<int, CalendarDayTradeCard>
     */
    public function run(string $tradingDate, Scope $scope, string $timezone): array
    {
        $dayStart = CarbonImmutable::parse($tradingDate, $timezone)->startOfDay();
        $dayEnd   = $dayStart->addDay();

        /** @var array<int, StrategyExecution> $executions */
        $executions = StrategyExecution::query()
            ->where('user_id', $scope->userId)
            ->where('status', ExecutionStatus::Closed->value)
            ->where('closed_at', '>=', $dayStart->utc())
            ->where('closed_at', '<',  $dayEnd->utc())
            ->when($scope->strategyVersionId, fn ($q, $v) => $q->where('strategy_version_id', $v))
            ->when($scope->strategyId, fn ($q, $s) => $q->whereHas(
                'strategyVersion',
                fn ($sub) => $sub->where('strategy_id', $s),
            ))
            ->when($scope->symbol, fn ($q, $sym) => $q->where('symbol', $sym))
            ->when($scope->market, fn ($q, $m) => $q->where('market', $m->value))
            ->when($scope->environment, fn ($q, $e) => $q->where('execution_environment', $e->value))
            ->orderBy('closed_at')
            ->orderBy('id')
            ->get();

        if ($executions->isEmpty()) {
            return [];
        }

        // Review-status lookup so the rollup doesn't fan out to N queries.
        $reviewStatus = DB::table('execution_reviews')
            ->whereIn('strategy_execution_id', $executions->pluck('id')->all())
            ->select(['strategy_execution_id', 'current_version_id'])
            ->get()
            ->keyBy('strategy_execution_id');

        // Group labels in one batch.
        $groupIds = $executions->pluck('execution_group_id')->filter()->unique()->values();
        $groupLabels = $groupIds->isEmpty()
            ? collect()
            : ExecutionGroup::query()
                ->whereIn('id', $groupIds->all())
                ->pluck('label', 'id');

        // Bucket by (group_id) or ('e', execution_id) for standalones.
        $buckets = [];
        foreach ($executions as $exec) {
            $key = $exec->execution_group_id !== null
                ? 'g:'.$exec->execution_group_id
                : 'e:'.$exec->id;
            $buckets[$key][] = $exec;
        }

        $cards = [];
        foreach ($buckets as $bucket) {
            $cards[] = $this->buildCard($bucket, $groupLabels, $reviewStatus);
        }

        // Chronological by earliest closed_at on this day.
        usort($cards, fn (CalendarDayTradeCard $a, CalendarDayTradeCard $b) => $a->closedAt <=> $b->closedAt);

        return $cards;
    }

    /**
     * @param array<int, StrategyExecution> $executions
     * @param \Illuminate\Support\Collection<int, string> $groupLabels  id => label
     * @param \Illuminate\Support\Collection $reviewStatus              exec_id => stdClass
     */
    private function buildCard(array $executions, $groupLabels, $reviewStatus): CalendarDayTradeCard
    {
        $first = $executions[0];
        $isGroup = $first->execution_group_id !== null;

        $pnl = '0';
        $rValues = [];
        $unreviewed = 0;
        $opened = null;
        $closed = null;
        $execIds = [];
        foreach ($executions as $exec) {
            $pnl = bcadd($pnl, (string) ($exec->realized_pnl ?? '0'), 2);
            if ($exec->realized_r !== null) {
                $rValues[] = (float) $exec->realized_r;
            }
            $review = $reviewStatus->get($exec->id);
            if ($review === null || $review->current_version_id === null) {
                $unreviewed++;
            }
            $execOpened = $exec->opened_at ? CarbonImmutable::parse($exec->opened_at, 'UTC') : null;
            $execClosed = CarbonImmutable::parse($exec->closed_at, 'UTC');
            if ($execOpened !== null && ($opened === null || $execOpened->lt($opened))) {
                $opened = $execOpened;
            }
            if ($closed === null || $execClosed->gt($closed)) {
                $closed = $execClosed;
            }
            $execIds[] = (int) $exec->id;
        }

        $avgR = $rValues === []
            ? null
            : number_format(array_sum($rValues) / count($rValues), 2, '.', '');

        if ($isGroup) {
            $label = $groupLabels->get($first->execution_group_id) ?? ('Trade #'.$first->execution_group_id);
            $glyph = 'group';
        } else {
            $direction = $first->direction?->value ?? 'long';
            $label = trim(($first->symbol ?? 'Trade').' '.$direction);
            $glyph = $direction;
        }

        return new CalendarDayTradeCard(
            executionGroupId:    $first->execution_group_id !== null ? (int) $first->execution_group_id : null,
            label:               $label,
            glyph:               $glyph,
            legCount:            count($executions),
            netPnl:              $pnl,
            avgR:                $avgR,
            openedAt:            $opened ?? $closed,
            closedAt:            $closed,
            unreviewedLegCount:  $unreviewed,
            totalLegCount:       count($executions),
            legExecutionIds:     $execIds,
        );
    }
}
