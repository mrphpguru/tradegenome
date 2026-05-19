<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: audit log mapping each legacy `trades` row to its new
 * `strategy_executions` row.
 *
 * KEPT FOREVER — even after Phase 5 completes and the legacy `trades`
 * table is dropped, this mapping remains as the historical record of
 * "legacy trade #N became execution #M on date D".
 *
 * Per docs/LEGACY_CUTOVER.md §10, this is also the rollback source —
 * `migration:rollback --user=N` walks this table to undo writes safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_trade_migrations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            // No FK on legacy_trade_id — the `trades` table will be dropped in
            // step 5h after the grace period, but this audit row must survive.
            $table->unsignedBigInteger('legacy_trade_id');

            $table->foreignId('strategy_execution_id')
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->timestamp('migrated_at');
            $table->timestamp('validated_at')->nullable();
            $table->decimal('replay_pnl_diff', 20, 8)->nullable();

            $table->timestamps();

            // Each legacy trade migrates exactly once. Re-running the migrator
            // for a user should be a no-op on already-migrated trades.
            $table->unique('legacy_trade_id');
            $table->index(['user_id', 'migrated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_trade_migrations');
    }
};
