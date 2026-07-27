<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 (docs/audit/2026-07-27-market-data-warehouse-audit.md, MF-17/MF-29/MF-32) — persist the
 * front future's circuit band + best-5 depth alongside `future_ref`/`spot_ref`. Verified live
 * 2026-07-27 against SmartAPI's FULL-mode quote (lowerCircuit/upperCircuit/depth.buy/depth.sell) —
 * data that was already being fetched every capture cycle and discarded at the DTO boundary.
 *
 * Scoped to the FRONT FUTURE only, not every option leg: per-strike depth (MF-17's full scope) is
 * a much larger volume decision — `option_chain_strikes` is already the highest-volume table in
 * the warehouse (15M rows / 6 weeks for one instrument) — and deserves its own retention/rollup
 * design before it's added, not a silent scope creep riding in on this migration.
 *
 * Kotak's equivalent fields are unverified (its `/quotes` normalization has no typed response and
 * the sidecar's single Neo session makes live field-discovery a deploy-time-only exercise) — these
 * columns stay NULL for Kotak-sourced captures until that discovery pass lands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->decimal('future_lower_circuit', 16, 4)->nullable()->after('spot_ref');
            $table->decimal('future_upper_circuit', 16, 4)->nullable()->after('future_lower_circuit');
            $table->json('future_depth')->nullable()->after('future_upper_circuit');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropColumn(['future_lower_circuit', 'future_upper_circuit', 'future_depth']);
        });
    }
};
