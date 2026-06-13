<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validation V2. Codified-strategy registry (Mode A). `ruleset` is JSON only — entries /
 * exits / risk as data; NO evaluation logic lives here (the StrategyEvaluator, a later
 * phase, interprets it). `influencer_id` null = a user/house-authored strategy;
 * `created_by` null = a global/system strategy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('influencer_id')->nullable()->constrained('influencers')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->json('instrument_scope')->nullable();
            $table->string('timeframe', 16)->nullable();
            $table->string('style', 16)->nullable();   // intraday | swing | positional | options
            $table->json('ruleset')->nullable();        // entries/exits/risk as data only
            $table->string('source_url')->nullable();
            $table->string('status', 16)->default('draft');
            $table->json('metadata_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_definitions');
    }
};
