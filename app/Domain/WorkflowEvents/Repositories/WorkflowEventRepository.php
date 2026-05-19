<?php

namespace App\Domain\WorkflowEvents\Repositories;

use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Friction-detection queries.
 *
 * Every method is user-scoped. There is no cross-user aggregation by design —
 * that would shift this from "workflow observation" into "analytics product".
 */
class WorkflowEventRepository
{
    public function countByTypeForUser(int $userId, CarbonImmutable $since): Collection
    {
        return WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('happened_at', '>=', $since)
            ->selectRaw('event_type, COUNT(*) as total')
            ->groupBy('event_type')
            ->pluck('total', 'event_type');
    }

    /**
     * For each opened execution, the seconds between opened → first added leg.
     * Returns a list of integers (seconds). Excludes executions with no follow-up leg.
     *
     * @return list<int>
     */
    public function secondsToFirstLegForUser(int $userId, CarbonImmutable $since): array
    {
        $opens = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'execution.opened')
            ->where('happened_at', '>=', $since)
            ->orderBy('happened_at')
            ->get(['subject_id', 'happened_at']);

        if ($opens->isEmpty()) {
            return [];
        }

        $executionIds = $opens->pluck('subject_id')->filter()->unique()->values();

        $firstLegs = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'execution.leg_added')
            ->whereIn('subject_id', $executionIds)
            ->orderBy('happened_at')
            ->get(['subject_id', 'happened_at'])
            ->groupBy('subject_id')
            ->map(fn ($events) => $events->first()->happened_at);

        $secondsList = [];
        foreach ($opens as $open) {
            $first = $firstLegs->get($open->subject_id);
            if ($first === null) {
                continue;
            }
            $secondsList[] = (int) $open->happened_at->diffInSeconds($first);
        }

        return $secondsList;
    }

    /**
     * Counts execution.action_failed by verb in the window.
     */
    public function actionFailuresByVerbForUser(int $userId, CarbonImmutable $since): Collection
    {
        return WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'execution.action_failed')
            ->where('happened_at', '>=', $since)
            ->get(['context'])
            ->groupBy(fn (WorkflowEvent $event) => $event->context['verb'] ?? 'unknown')
            ->map->count();
    }

    /**
     * For each closed execution, the seconds between close → journal save (if any).
     *
     * @return list<int>
     */
    public function journalLagSecondsForUser(int $userId, CarbonImmutable $since): array
    {
        $closes = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'execution.closed')
            ->where('happened_at', '>=', $since)
            ->get(['subject_id', 'happened_at']);

        if ($closes->isEmpty()) {
            return [];
        }

        $executionIds = $closes->pluck('subject_id')->filter()->unique()->values();

        $journalSaves = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'journal.saved')
            ->whereIn('subject_id', $executionIds)
            ->orderBy('happened_at')
            ->get(['subject_id', 'happened_at'])
            ->groupBy('subject_id')
            ->map(fn ($events) => $events->first()->happened_at);

        $lags = [];
        foreach ($closes as $close) {
            $journal = $journalSaves->get($close->subject_id);
            if ($journal === null) {
                continue;
            }
            $lags[] = (int) $close->happened_at->diffInSeconds($journal);
        }

        return $lags;
    }

    /**
     * Count of execution.closed events with no journal.saved within the window.
     */
    public function closesWithoutJournalForUser(int $userId, CarbonImmutable $since): int
    {
        $closedIds = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'execution.closed')
            ->where('happened_at', '>=', $since)
            ->pluck('subject_id')
            ->filter()
            ->unique();

        if ($closedIds->isEmpty()) {
            return 0;
        }

        $journaledIds = WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'journal.saved')
            ->whereIn('subject_id', $closedIds)
            ->pluck('subject_id')
            ->unique();

        return $closedIds->diff($journaledIds)->count();
    }

    /**
     * Workspace re-visits: executions viewed more than N distinct sessions in the window.
     */
    public function workspaceRevisitsForUser(int $userId, CarbonImmutable $since, int $threshold = 3): Collection
    {
        return WorkflowEvent::query()
            ->where('user_id', $userId)
            ->where('event_type', 'workspace.viewed')
            ->where('happened_at', '>=', $since)
            ->whereNotNull('subject_id')
            ->whereNotNull('session_hash')
            ->selectRaw('subject_id, COUNT(DISTINCT session_hash) as sessions')
            ->groupBy('subject_id')
            ->having('sessions', '>=', $threshold)
            ->pluck('sessions', 'subject_id');
    }

    public function wipeForUser(int $userId): int
    {
        return WorkflowEvent::query()->where('user_id', $userId)->delete();
    }
}
