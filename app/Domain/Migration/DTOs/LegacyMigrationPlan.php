<?php

namespace App\Domain\Migration\DTOs;

use App\Domain\Migration\Enums\AnomalyKind;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Per-user migration plan — the complete transform map for one user's
 * legacy trades, built during dry-run. Carries all per-trade diffs plus
 * an anomaly summary so the operator can decide whether to proceed.
 */
final readonly class LegacyMigrationPlan
{
    /**
     * @param  list<LegacyTradeDiff>  $diffs
     */
    public function __construct(
        public User $user,
        public CarbonImmutable $generatedAt,
        public array $diffs,
    ) {
    }

    public function tradeCount(): int
    {
        return count($this->diffs);
    }

    public function anomalyCount(): int
    {
        $count = 0;
        foreach ($this->diffs as $diff) {
            $count += count($diff->anomalies);
        }

        return $count;
    }

    public function hasAnomalies(): bool
    {
        return $this->anomalyCount() > 0;
    }

    /**
     * Tally of anomaly kinds across all diffs for the summary table.
     *
     * @return array<value-of<AnomalyKind>, int>
     */
    public function anomalyBreakdown(): array
    {
        $tally = [];
        foreach ($this->diffs as $diff) {
            foreach ($diff->anomalies as $anomaly) {
                $key = $anomaly->kind->value;
                $tally[$key] = ($tally[$key] ?? 0) + 1;
            }
        }

        return $tally;
    }
}
