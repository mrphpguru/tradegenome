<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Canonical Candle Identity (Market Data v1, Step 2.5). Removes `source` from the
 * market_candles identity so there is exactly ONE canonical candle per
 * (instrument, granularity, contract_expiry, ts) — provider becomes provenance, not a
 * parallel series. See docs/api-work/04_MARKET_DATA_CONTROL_PLANE.md §5A.
 *
 * `contract_expiry` STAYS in the key (it separates NIFTY spot '' from front future 'front').
 * `revision` / `lifecycle_state` are attributes, never in the key — that is what makes a second
 * canonical candle for one identity a structural duplicate-key error.
 *
 * Safe because the warehouse has zero cross-source collisions today (verified: candles are
 * single-source). The up() re-asserts that guard and REFUSES to run if any collision exists, so
 * the ADD UNIQUE can never fail on live data.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Pre-flight invariant guard: unifying identity must not silently merge two distinct rows.
        $collisions = DB::table('market_candles')
            ->select('instrument', 'granularity', 'contract_expiry', 'ts')
            ->groupBy('instrument', 'granularity', 'contract_expiry', 'ts')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        if ($collisions > 0) {
            throw new RuntimeException(
                "Refusing to unify candle identity: {$collisions} (instrument,granularity,contract_expiry,ts) ".
                'group(s) have rows from more than one source. Resolve/merge these before removing source '.
                'from the identity (Market Data v1 §5A).'
            );
        }

        Schema::table('market_candles', function (Blueprint $table) {
            $table->dropUnique('market_candles_identity'); // (instrument, granularity, source, contract_expiry, ts)
            $table->unique(['instrument', 'granularity', 'contract_expiry', 'ts'], 'market_candles_canonical');
        });
    }

    public function down(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            $table->dropUnique('market_candles_canonical');
            $table->unique(['instrument', 'granularity', 'source', 'contract_expiry', 'ts'], 'market_candles_identity');
        });
    }
};
