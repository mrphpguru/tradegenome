<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Strategy Thesis — the permanent, immutable-after-lock spine of Pillar 3
 * (docs/STRATEGY_CREATION_WIZARD.md). One pre-registered thesis per strategy definition,
 * capturing what the trader declared *before* any evidence. Survives strategy edits,
 * deployments and forward tests; read by every downstream surface.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_theses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_definition_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('intent', 32);                 // ThesisIntent
            $table->string('edge_thesis', 32);            // EdgeThesis — the "why"
            $table->string('frequency_expectation', 16);  // TradeFrequency
            $table->string('holding_expectation', 16);    // HoldingExpectation
            $table->json('regime_expectation');           // { works:[], avoid:[] } of Regime
            $table->json('failure_criteria');             // kill-switches
            $table->json('capital_plan');                 // { mode, amount, portfolio_pct }
            $table->unsignedTinyInteger('confidence');     // 1–10, pre-test
            $table->string('predicted_failure', 32);      // PredictedFailure (the Fingerprint)

            $table->dateTime('locked_at')->nullable();    // immutable once set
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_theses');
    }
};
