<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Workflow events anchored on `happened_at`.
 *
 * The events table is the raw signal for friction metrics (reflection lag,
 * decision hesitation, abandoned workflows). Scope filters beyond user_id
 * are intentionally NOT applied here — workflow events are not always
 * tied to a specific strategy/symbol/market, so filtering would silently
 * drop events the consumer is asking about.
 *
 * Returns typed Eloquent Collection. No computation.
 */
final class WorkflowEventsInPeriod
{
    /**
     * Optionally narrow to a specific event_type. Returns all event types
     * when null.
     *
     * @return Collection<int, WorkflowEvent>
     */
    public function run(Period $period, Scope $scope, ?string $eventType = null): Collection
    {
        return WorkflowEvent::query()
            ->where('user_id', $scope->userId)
            ->where('happened_at', '>=', $period->start->utc())
            ->where('happened_at', '<',  $period->end->utc())
            ->when($eventType, fn ($q, $t) => $q->where('event_type', $t))
            ->orderBy('happened_at')
            ->orderBy('id')
            ->get();
    }
}
