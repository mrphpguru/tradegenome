<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A resumable research-study draft (Strategy Creation Wizard, Phase 2). A draft may be
 * incomplete or inexpressible — it is the scratch state before Lock. At Lock it becomes a real
 * StrategyDefinition (ruleset) + a locked StrategyThesis, and the draft is deleted. Nothing
 * here is runnable until locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Identity / claim (Step 1)
            $table->string('name')->nullable();
            $table->string('source', 32)->nullable();          // own_idea | plain_english | influencer
            $table->string('source_url')->nullable();
            $table->string('claimed_edge')->nullable();
            $table->unsignedTinyInteger('claim_win_min')->nullable();
            $table->unsignedTinyInteger('claim_win_max')->nullable();
            $table->decimal('claim_pf', 6, 2)->nullable();
            $table->text('notes')->nullable();

            // Market scope (Step 2)
            $table->string('instrument')->nullable();
            $table->string('timeframe', 8)->nullable();
            $table->string('direction', 8)->nullable();         // bull | bear | both
            $table->string('style', 16)->nullable();

            // Thesis (Steps 0, 0.1–0.7, 6.5)
            $table->string('intent', 32)->nullable();
            $table->string('edge_thesis', 32)->nullable();
            $table->string('frequency_expectation', 16)->nullable();
            $table->string('holding_expectation', 16)->nullable();
            $table->json('regime_works')->nullable();
            $table->json('regime_avoid')->nullable();
            $table->json('failure_criteria')->nullable();
            $table->json('capital_plan')->nullable();
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->string('predicted_failure', 32)->nullable();

            // Rules (Steps 3–5), stored in the wizard's friendly shape (not the engine DSL)
            $table->json('rules')->nullable();

            $table->unsignedTinyInteger('current_step')->default(0);
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_drafts');
    }
};
