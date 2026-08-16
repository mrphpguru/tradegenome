<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When this policy was last swept, so `cadence_seconds` can finally mean something.
 *
 * The column lives on `collection_policies` because that is where cadence is declared: a policy
 * says "collect this set no more often than every N seconds", and the record of when that last
 * happened belongs beside the rule it satisfies rather than in a separate scheduling store.
 *
 * Nullable, and null means "never swept" — a newly onboarded policy is due immediately rather than
 * waiting out a cadence it has no history for.
 *
 * Deliberately NOT derived from `instrument_bars`. The freshest stored bar answers "how current is
 * our data", not "when did we last ask" — and those diverge exactly when it matters: a closed
 * market returns nothing, the newest bar stops advancing, and a freshness-based gate would then
 * conclude the series is stale and re-ask on every single tick, forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_policies', function (Blueprint $table) {
            $table->timestamp('last_attempted_at')->nullable()->after('backfill_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('collection_policies', function (Blueprint $table) {
            $table->dropColumn('last_attempted_at');
        });
    }
};
