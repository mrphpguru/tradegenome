<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist the forward win rate + profit factor onto each snapshot. The advancer already
 * computes both (BacktestSummary); storing them lets kill-switch monitoring check a thesis's
 * min-win-rate / min-PF criteria without recomputing. Additive, nullable (PF is null when
 * there are no losing trades).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forward_test_snapshots', function (Blueprint $t) {
            $t->decimal('win_rate_pct', 6, 2)->nullable()->after('trades_completed');
            $t->decimal('profit_factor', 8, 2)->nullable()->after('win_rate_pct');
        });
    }

    public function down(): void
    {
        Schema::table('forward_test_snapshots', fn (Blueprint $t) => $t->dropColumn(['win_rate_pct', 'profit_factor']));
    }
};
