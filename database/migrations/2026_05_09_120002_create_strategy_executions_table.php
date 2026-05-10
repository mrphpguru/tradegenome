<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_executions', function (Blueprint $table) {
            $table->id();

            // Denormalized owner — fast user-scoped queries without joining through version → strategy.
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('strategy_version_id')
                ->constrained('strategy_versions')
                ->cascadeOnDelete();

            // Instrument
            $table->string('symbol', 32);
            $table->string('market', 16);

            // Position direction (overall) — distinct from per-leg side
            $table->string('direction', 8);

            // Context
            $table->string('session_type', 16)->nullable();
            $table->string('market_regime', 16)->nullable();
            $table->string('execution_environment', 16)->default('live');

            // Backtest grouping — column reserved; FK added in Phase 6 alongside backtest_runs table
            $table->unsignedBigInteger('backtest_run_id')->nullable();

            // Plan (intent)
            $table->decimal('planned_quantity', 20, 8)->nullable();
            $table->decimal('planned_entry',    20, 8)->nullable();
            $table->decimal('planned_stop',     20, 8)->nullable();
            $table->decimal('planned_target',   20, 8)->nullable();

            // Realized (computed at close, persisted; audit command verifies in Phase 6)
            $table->decimal('realized_pnl', 20, 8)->nullable();
            $table->decimal('realized_r',    8, 2)->nullable();

            // Lifecycle
            $table->string('status', 16);
            $table->timestamp('planned_at');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->timestamps();

            // Hot-path indexes
            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'opened_at']);
            $table->index(['user_id', 'execution_environment', 'status']);
            $table->index('strategy_version_id');
            $table->index('symbol');
            $table->index('backtest_run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_executions');
    }
};
