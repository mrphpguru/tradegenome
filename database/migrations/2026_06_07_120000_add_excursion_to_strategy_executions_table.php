<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MFE/MAE (max favorable / adverse excursion) — Market Data Consumer #1.
 *
 * Stored execution outcome attributes alongside realized_pnl / realized_r:
 * immutable once the trade window + historical candles are fixed, computed by an
 * idempotent enrichment action OUTSIDE the deterministic replay path. All nullable
 * — natively-captured or not-yet-enriched executions keep null. excursion_computed_at
 * is set only on a successful compute, so missing-data executions are naturally retryable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->decimal('mfe_points', 16, 8)->nullable()->after('realized_r');
            $table->decimal('mae_points', 16, 8)->nullable()->after('mfe_points');
            $table->decimal('mfe_percent', 12, 4)->nullable()->after('mae_points');
            $table->decimal('mae_percent', 12, 4)->nullable()->after('mfe_percent');
            $table->decimal('mfe_r', 10, 2)->nullable()->after('mae_percent');
            $table->decimal('mae_r', 10, 2)->nullable()->after('mfe_r');
            $table->timestamp('excursion_computed_at')->nullable()->after('mae_r');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropColumn([
                'mfe_points', 'mae_points', 'mfe_percent', 'mae_percent',
                'mfe_r', 'mae_r', 'excursion_computed_at',
            ]);
        });
    }
};
