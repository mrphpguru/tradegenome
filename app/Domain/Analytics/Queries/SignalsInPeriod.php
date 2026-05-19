<?php

namespace App\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Models\BehavioralSignal;
use Illuminate\Database\Eloquent\Collection;

/**
 * Behavioral signals for a user, anchored on `detected_at`.
 *
 * Excludes signals in Rejected/Superseded status by default — those are
 * historical artifacts (the trader or the engine has explicitly invalidated
 * them) and including them in analytics would over-count behavior.
 *
 * Returns typed Eloquent Collection. No computation, no aggregation.
 */
final class SignalsInPeriod
{
    /**
     * @return Collection<int, BehavioralSignal>
     */
    public function run(Period $period, Scope $scope): Collection
    {
        return BehavioralSignal::query()
            ->where('user_id', $scope->userId)
            ->whereNotIn('status', [
                BehavioralSignalStatus::Rejected->value,
                BehavioralSignalStatus::Superseded->value,
            ])
            ->where('detected_at', '>=', $period->start->utc())
            ->where('detected_at', '<',  $period->end->utc())
            ->when($scope->strategyVersionId, fn ($q, $v) => $q->where('strategy_version_id', $v))
            ->when($scope->strategyId, fn ($q, $s) => $q->whereHas(
                'strategyVersion',
                fn ($sv) => $sv->where('strategy_id', $s),
            ))
            ->orderBy('detected_at')
            ->orderBy('id')
            ->get();
    }
}
