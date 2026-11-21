<?php

namespace Tests\Support\MarketData;

use Illuminate\Support\Facades\DB;

/**
 * The collection policy that authorises live bar sync for an instrument (collection_policies is the sole authority
 * since the 2026-08-05 cutover): without it CandleSyncService skips the instrument's watch-set entry.
 */
trait SeedsCollectionPolicy
{
    protected function enableLiveBars(int $instrumentId, string $granularity = 'm1'): void
    {
        DB::table('collection_policies')->insert([
            'scope_type' => 'instrument', 'scope_id' => $instrumentId, 'fact_type' => 'bars',
            'granularity' => $granularity, 'cadence_seconds' => 60, 'history_depth_days' => 30,
            'provider_precedence' => json_encode(['smartapi']), 'is_prospective_only' => false,
            'is_active' => true, 'live_enabled' => true, 'backfill_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
