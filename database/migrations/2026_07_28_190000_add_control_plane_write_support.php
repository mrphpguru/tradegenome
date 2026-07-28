<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control Center slice B — gaps #3, #4 and #5 (docs/api-work/MARKET_DATA_CONTROL_CENTER.md §11).
 *
 * #4 · backfill_enabled / live_enabled. Historical and live collection are separate decisions —
 * "give me 365 days of bars but do not poll live" is a legitimate configuration. Today that is
 * encoded IMPLICITLY in nullable columns (`history_depth_days` null means forward-only,
 * `cadence_seconds` null means no live), which is exactly the encoding smell the domain model
 * rejected in `contract_expiry=''` meaning spot. Implicit encodings are unreadable to a UI and
 * ambiguous to a reader; these make the two intents explicit and independently togglable.
 *
 * #3 · selector. Options are the platform's dominant storage cost and strike selection is the
 * single biggest lever on it — "ATM ±5" against "full chain" is a 21× difference for one NIFTY
 * weekly board. Until now there was no representation for it at all. Stored as JSON because the
 * modes have different shapes: {mode:atm_band, band:5} vs {mode:by_oi, min:50000}.
 *
 * #5 · policy_changes. Every mutation to what the platform collects is recorded with its before
 * and after state, its operator, and the volume estimate AT THE TIME it was applied. Without it,
 * "why did storage triple on the 3rd?" is unanswerable and there is no way back. Recording the
 * estimate as-applied matters: it is the number the operator was shown and acted on, and it is
 * what later makes a bad projection debuggable rather than deniable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_policies', function (Blueprint $table) {
            // #4 — explicit intents. Defaults preserve today's behaviour exactly: existing rows
            // with a cadence are live, and those with a history depth also backfill.
            $table->boolean('live_enabled')->default(true)->after('is_active');
            $table->boolean('backfill_enabled')->default(false)->after('live_enabled');

            // #3 — strike selection for option products. Null means "every instrument in scope",
            // which is the correct reading for futures and cash.
            $table->json('selector')->nullable()->after('granularity');
        });

        // #5 — the audit trail.
        Schema::create('policy_changes', function (Blueprint $table) {
            $table->id();
            $table->string('scope_type', 16);
            $table->unsignedBigInteger('scope_id');
            $table->string('summary', 255);          // human sentence, for the trail
            $table->json('before');                  // policy rows as they were
            $table->json('after');                   // policy rows as applied
            $table->unsignedBigInteger('rows_before')->default(0);
            $table->unsignedBigInteger('rows_after')->default(0);
            $table->json('warnings')->nullable();    // what the operator was shown before applying
            $table->string('reason', 500)->nullable();
            $table->foreignId('applied_by')->constrained('users');
            $table->dateTime('applied_at');
            $table->dateTime('reverted_at')->nullable();
            $table->unsignedBigInteger('reverted_by_change_id')->nullable();
            $table->timestamps();

            $table->index(['scope_type', 'scope_id'], 'policy_changes_scope_idx');
            $table->index('applied_at', 'policy_changes_applied_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_changes');

        Schema::table('collection_policies', function (Blueprint $table) {
            $table->dropColumn(['live_enabled', 'backfill_enabled', 'selector']);
        });
    }
};
