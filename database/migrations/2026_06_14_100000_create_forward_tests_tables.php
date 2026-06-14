<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FT-1 Forward Test Engine (docs/FT-1_FORWARD_TEST_ENGINE.md). A deployment freezes a
 * strategy's ruleset + cost model + in-sample baseline; an append-only snapshot ledger records
 * daily forward performance (the only durable record — current state is re-derived).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forward_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('strategy_definition_id')->constrained()->cascadeOnDelete();
            $table->string('instrument');
            $table->string('granularity', 8);
            $table->json('ruleset_snapshot');         // frozen at deploy — edits to the source must not rewrite history
            $table->json('cost_model');
            $table->decimal('starting_capital', 18, 2);
            $table->json('baseline');                 // in-sample BacktestExpectation captured at deploy
            $table->unsignedInteger('warmup_bars')->default(0);
            $table->string('status', 16)->default('active'); // active | paused | stopped
            $table->dateTime('deployed_at');
            $table->dateTime('last_evaluated_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('strategy_definition_id');
        });

        Schema::create('forward_test_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('forward_test_id')->constrained()->cascadeOnDelete();
            $table->date('as_of_date');
            $table->unsignedInteger('bars_evaluated')->default(0);
            $table->unsignedInteger('signals_to_date')->default(0);
            $table->unsignedInteger('trades_completed')->default(0);
            $table->json('open_position')->nullable();
            $table->decimal('gross_capital', 18, 2)->default(0);
            $table->decimal('net_capital', 18, 2)->default(0);
            $table->decimal('net_return_pct', 12, 4)->default(0);
            $table->decimal('net_max_drawdown_pct', 12, 4)->default(0);
            $table->json('deviation')->nullable();    // live − baseline, with live n
            $table->timestamp('created_at')->nullable();

            $table->unique(['forward_test_id', 'as_of_date']); // idempotent daily advance
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forward_test_snapshots');
        Schema::dropIfExists('forward_tests');
    }
};
