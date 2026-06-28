<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persists the latest backtest per strategy so the Lab's Backtest tab can show a saved run
 * without recomputing on every visit. One row per strategy (the most recent run); a re-run
 * overwrites it. `config_fingerprint` encodes every input (strategy version + window + costs),
 * so the workspace can tell when criteria changed and a re-run is warranted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_backtests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_definition_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('config_fingerprint');
            $table->date('from_date');
            $table->date('to_date');
            $table->string('granularity', 8);
            $table->decimal('capital', 16, 2);
            $table->decimal('brokerage', 10, 2);
            $table->decimal('exchange_bps', 8, 4);
            $table->decimal('stt_bps', 8, 4);
            $table->decimal('slippage_bps', 8, 4);
            $table->timestamp('strategy_updated_at')->nullable();
            $table->longText('result');            // serialized LabBacktestResult (classes loaded on read)
            $table->json('summary_json')->nullable();
            $table->timestamp('ran_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_backtests');
    }
};
