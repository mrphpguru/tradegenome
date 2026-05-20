<?php

namespace App\Domain\Seeds\Verifiers;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Support\PnlCalculator;
use App\Domain\Seeds\Models\SeedProvenance;

/**
 * Replay-integrity check for seeded executions.
 *
 * Recomputes `realized_pnl` from each execution's trade_legs using
 * PnlCalculator (the same code path the production ExecutionLifecycleOrchestrator
 * uses internally) and asserts it matches the stored value within
 * tolerance. This is what `Scenario::withReplayVerification()` exists
 * for in spirit (per docs/task.md §5) — the determinism canary that
 * proves a closed execution's pnl can be reproduced from its legs.
 *
 * Tolerance is 0.01 to absorb decimal-string rounding in the seeded
 * Float -> string -> bcmath path.
 *
 * Intentionally NOT calling ExecutionLifecycleOrchestrator::replay()
 * directly — replay() has side effects (creates draft reviews,
 * synchronises signals, fires workflow events) that would mutate the
 * seeded state. The integrity question we care about is "do the legs
 * still reproduce the stored pnl?", which is a pure recomputation.
 */
final class ReplayIntegrityChecker
{
    public const TOLERANCE = '0.01';

    /**
     * @return array{ok: bool, checked: int, mismatches: array<int, array{execution_id: int, stored: string, recomputed: string, delta: string}>}
     */
    public function check(?int $userId = null, ?string $scenarioId = null): array
    {
        $query = StrategyExecution::query()
            ->where('status', ExecutionStatus::Closed->value)
            ->whereNotNull('realized_pnl')
            ->with('legs');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($scenarioId !== null) {
            $executionIds = SeedProvenance::query()
                ->where('entity_type', 'execution')
                ->where('seed_scenario', $scenarioId)
                ->pluck('entity_id');
            $query->whereIn('id', $executionIds);
        }

        $executions = $query->get();

        $mismatches = [];

        foreach ($executions as $execution) {
            if ($execution->legs->isEmpty()) {
                continue;
            }

            $stored = (string) $execution->realized_pnl;
            $recomputed = PnlCalculator::realizedFromLegs($execution->legs);
            $delta = bcsub($stored, $recomputed, 8);
            $absDelta = bccomp($delta, '0', 8) >= 0 ? $delta : bcmul($delta, '-1', 8);

            if (bccomp($absDelta, self::TOLERANCE, 8) > 0) {
                $mismatches[] = [
                    'execution_id' => $execution->id,
                    'stored'       => $stored,
                    'recomputed'   => $recomputed,
                    'delta'        => $delta,
                ];
            }
        }

        return [
            'ok'         => $mismatches === [],
            'checked'    => $executions->count(),
            'mismatches' => $mismatches,
        ];
    }
}
