<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\CalendarDay;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Per-trading-day rollup of closed executions for the Portfolio
 * Calendar (CAL-1A).
 *
 * Trading-day = DATE(closed_at) in the user's timezone. Same
 * anchoring convention as the rest of the analytics layer: pull
 * rows in UTC, project to user TZ in PHP. Keeps the query
 * SQLite-compatible (no CONVERT_TZ) and keeps timezone math in
 * one place.
 *
 * Returns a `Y-m-d` keyed array of CalendarDay. Empty days are
 * not populated — the view iterates the calendar grid and falls
 * back to CalendarDay::empty($date) for missing keys.
 *
 * Two cheap round-trips: one for execution + review status, one
 * for journal counts. Kept separate from the main aggregate so
 * neither query carries the other's joins.
 */
final class DailyRollupsInMonth
{
    /**
     * @return array<string, CalendarDay>  Y-m-d (user TZ) → CalendarDay
     */
    public function run(Period $period, Scope $scope, string $timezone): array
    {
        $execRows = StrategyExecution::query()
            ->leftJoin('execution_reviews', 'execution_reviews.strategy_execution_id', '=', 'strategy_executions.id')
            ->where('strategy_executions.user_id', $scope->userId)
            ->where('strategy_executions.status', ExecutionStatus::Closed->value)
            ->where('strategy_executions.closed_at', '>=', $period->start->utc())
            ->where('strategy_executions.closed_at', '<',  $period->end->utc())
            ->when($scope->strategyVersionId, fn ($q, $v) => $q->where('strategy_executions.strategy_version_id', $v))
            ->when($scope->strategyId, fn ($q, $s) => $q->whereHas(
                'strategyVersion',
                fn ($sub) => $sub->where('strategy_id', $s),
            ))
            ->when($scope->symbol, fn ($q, $sym) => $q->where('strategy_executions.symbol', $sym))
            ->when($scope->market, fn ($q, $m) => $q->where('strategy_executions.market', $m->value))
            ->when($scope->environment, fn ($q, $e) => $q->where('strategy_executions.execution_environment', $e->value))
            ->select([
                'strategy_executions.id',
                'strategy_executions.closed_at',
                'strategy_executions.realized_pnl',
                'strategy_executions.strategy_version_id',
                'strategy_executions.execution_group_id',
                DB::raw('execution_reviews.current_version_id AS review_current_version_id'),
                DB::raw('execution_reviews.id AS review_id'),
            ])
            ->get();

        $journalRows = JournalEntry::query()
            ->whereIn('strategy_execution_id', $execRows->pluck('id')->all())
            ->select(['strategy_execution_id', 'created_at'])
            ->get();

        $byDay = [];

        foreach ($execRows as $row) {
            $closedAtUtc = CarbonImmutable::parse($row->closed_at, 'UTC');
            $date = $closedAtUtc->setTimezone($timezone)->format('Y-m-d');

            if (! isset($byDay[$date])) {
                $byDay[$date] = [
                    'pnl'            => '0',
                    'count'          => 0,
                    'strategies'     => [],
                    'groupKeys'      => [],
                    'missingReviews' => 0,
                    'journalCount'   => 0,
                ];
            }

            $byDay[$date]['pnl']   = bcadd($byDay[$date]['pnl'], (string) $row->realized_pnl, 2);
            $byDay[$date]['count'] += 1;
            if ($row->strategy_version_id !== null) {
                $byDay[$date]['strategies'][(int) $row->strategy_version_id] = true;
            }
            // Trade-idea grouping: an ExecutionGroup is one trade idea
            // (multi-leg structure), a standalone execution is its own
            // trade idea. Standalones are deduped by execution id so
            // each standalone counts exactly once.
            $groupKey = $row->execution_group_id !== null
                ? 'g:'.$row->execution_group_id
                : 'e:'.$row->id;
            $byDay[$date]['groupKeys'][$groupKey] = true;

            if ($row->review_id === null || $row->review_current_version_id === null) {
                $byDay[$date]['missingReviews'] += 1;
            }
        }

        // Journal entries: count by trading day inferred from the
        // execution they're attached to. A journal written for a
        // trade closed Wed counts under Wed regardless of when it
        // was authored — matches "did I close the loop on that day".
        $execClosedAt = $execRows->keyBy('id');
        foreach ($journalRows as $journal) {
            $exec = $execClosedAt->get($journal->strategy_execution_id);
            if ($exec === null) {
                continue;
            }
            $date = CarbonImmutable::parse($exec->closed_at, 'UTC')->setTimezone($timezone)->format('Y-m-d');
            if (isset($byDay[$date])) {
                $byDay[$date]['journalCount'] += 1;
            }
        }

        $result = [];
        foreach ($byDay as $date => $bucket) {
            $result[$date] = new CalendarDay(
                date:                         $date,
                dayPnl:                       $bucket['pnl'],
                executionCount:               $bucket['count'],
                groupCount:                   count($bucket['groupKeys']),
                distinctStrategyVersionCount: count($bucket['strategies']),
                journalCount:                 $bucket['journalCount'],
                hasReviewGap:                 $bucket['missingReviews'] > 0,
            );
        }

        ksort($result);

        return $result;
    }
}
