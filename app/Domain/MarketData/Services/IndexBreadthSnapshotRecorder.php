<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\IndexBreadthSnapshot;
use Carbon\CarbonImmutable;

/**
 * MF-23 (Phase 0) — persists what `IndexBreadthService::breadthFor()` already computes, so "today
 * vs the last 20 sessions" (Beat #1 Day, Morning Brief) becomes possible. `IndexBreadthService`
 * itself is unchanged — it stays a pure derive-on-read live quote (the market-cockpit read path
 * still calls it directly); this is a separate, additive write path for the scheduled snapshot.
 */
final class IndexBreadthSnapshotRecorder
{
    public function __construct(private readonly IndexBreadthService $breadth) {}

    public function snapshot(string $indexKey, ?CarbonImmutable $at = null): ?IndexBreadthSnapshot
    {
        $at ??= CarbonImmutable::now();
        $reading = $this->breadth->breadthFor($indexKey);

        if (! $reading->hasData()) {
            return null;   // nothing quoted — don't record a false zero
        }

        return IndexBreadthSnapshot::updateOrCreate(
            ['index_key' => $indexKey, 'snapshot_at' => $at->utc()->startOfMinute()],
            [
                'advances' => $reading->advances, 'declines' => $reading->declines,
                'unchanged' => $reading->unchanged, 'quoted' => $reading->quoted, 'total' => $reading->total,
            ],
        );
    }
}
