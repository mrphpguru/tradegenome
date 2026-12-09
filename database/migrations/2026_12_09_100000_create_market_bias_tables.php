<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bias record (106_BIAS_RECORD.md; owner 9 Dec 2026: "record the bias in detail for every market, every instrument
 * and every strategy … database optimisation is important").
 *
 * market_bias_runs: each timeframe's regime label as runs — one row when the label or the volatility changes, never
 *   one per candle. "The label at t" = the newest run with known_ms <= t (one index seek). Written by each market's
 *   chart job from its own regime rows (the chart's numbers). No foreign keys, as instrument_bars.
 * setup_biases: one row per strategy setup — what the bias said when its card went out, keyed by the setup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_bias_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('instrument_id');
            $table->string('tf', 4);
            $table->string('version', 12);
            $table->string('label', 16);
            $table->string('volatility', 12)->nullable();
            $table->unsignedBigInteger('opened_ms');   // the run's first bar opened
            $table->unsignedBigInteger('known_ms');    // the run's first bar closed: from here the label is known
            $table->unsignedBigInteger('last_ms');     // the newest bar of the run seen so far (closed)
            $table->unsignedInteger('bars')->default(1);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->unique(['instrument_id', 'tf', 'known_ms'], 'mbr_at_uq');
        });

        Schema::create('setup_biases', function (Blueprint $table) {
            $table->id();
            $table->string('engine', 16);
            $table->unsignedBigInteger('instrument_id');
            $table->string('setup_key', 64);
            $table->unsignedBigInteger('at_ms');
            $table->string('side', 5)->nullable();
            $table->string('bias', 5);                 // long | short | WAIT (bias-0.1: 4H 1H 30M 15M, majority)
            $table->string('relation', 8)->nullable(); // with | wait | against the setup's side
            $table->unsignedTinyInteger('bull');
            $table->unsignedTinyInteger('bear');
            $table->smallInteger('meter')->nullable(); // the chart's agreement meter, −100 … +100
            $table->string('l_1d', 16)->nullable();
            $table->string('l_4h', 16)->nullable();
            $table->string('l_1h', 16)->nullable();
            $table->string('l_30m', 16)->nullable();
            $table->string('l_15m', 16)->nullable();
            $table->string('l_5m', 16)->nullable();
            $table->string('v_4h', 12)->nullable();
            $table->string('v_1h', 12)->nullable();
            $table->string('missing', 32)->nullable(); // timeframes with no closed label at that moment
            $table->string('source', 8);               // live | backfill
            $table->string('versions', 32);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['engine', 'instrument_id', 'setup_key'], 'sb_setup_uq');
            $table->index(['instrument_id', 'at_ms'], 'sb_at_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_biases');
        Schema::dropIfExists('market_bias_runs');
    }
};
