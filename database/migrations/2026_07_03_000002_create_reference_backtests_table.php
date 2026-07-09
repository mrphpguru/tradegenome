<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Strategy Library · Reference Backtests (docs/strategy-lab/strategy-factory/04 §3, 10 §3, ADR-004).
 * Computed evidence: the house runs each Deployable catalog entry through the real backtest engine
 * over the real warehouse and stores the result here. House-shared (not per-user) — the only place
 * the Library persists performance numbers, and only for strategies the engine genuinely ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_backtests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('strategy_definition_id')->constrained()->cascadeOnDelete();
            $table->string('instrument');
            $table->string('granularity', 8);
            $table->date('window_from');
            $table->date('window_to');
            $table->unsignedInteger('candles_count')->default(0);
            $table->unsignedInteger('trades')->default(0);
            $table->json('metrics');
            $table->string('engine_version');
            $table->string('band_config_version')->nullable();
            $table->timestamp('computed_at');
            $table->timestamps();

            $table->unique(['strategy_definition_id', 'instrument', 'granularity'], 'ref_bt_strategy_scope_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_backtests');
    }
};
