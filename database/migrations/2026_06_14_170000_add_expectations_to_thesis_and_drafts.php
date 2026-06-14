<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trader performance expectations (Strategy Fingerprint) — what the trader *expects* before any
 * evidence: win rate, profit factor, monthly trades, drawdown. NOT engine outputs; the
 * pre-registered numbers the verdict later confronts. Added to both the draft and the thesis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_theses', fn (Blueprint $t) => $t->json('expectations')->nullable()->after('predicted_failure'));
        Schema::table('strategy_drafts', fn (Blueprint $t) => $t->json('expectations')->nullable()->after('predicted_failure'));
    }

    public function down(): void
    {
        Schema::table('strategy_theses', fn (Blueprint $t) => $t->dropColumn('expectations'));
        Schema::table('strategy_drafts', fn (Blueprint $t) => $t->dropColumn('expectations'));
    }
};
