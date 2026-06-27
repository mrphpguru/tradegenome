<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Strategy Builder Phase 2b (docs/strategy-lab/STRATEGY_BUILDER.md): persist the canonical
 * StrategyProcess (the guarded state machine) alongside the compiled `ruleset`. Additive +
 * nullable — systematic strategies leave it null and keep running through StrategyEvaluator;
 * sequential (discretionary) strategies store their process here and run via SequenceEvaluator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_definitions', function (Blueprint $table) {
            $table->json('process_json')->nullable()->after('ruleset');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_definitions', function (Blueprint $table) {
            $table->dropColumn('process_json');
        });
    }
};
