<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every step of every live strategy setup, forming to SL / target (doc 96 W2b, contracts/setup_step.schema.json).
 * Sentinel's alert loop writes each step to its outbox file first; strategy:ingest-setup-steps copies it here.
 * Market facts, not a user's data: like instrument_bars, no user_id (the trades a user took link to it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_setup_steps', function (Blueprint $t) {
            $t->id();
            $t->string('source_id', 64)->unique();
            $t->string('market', 16);
            $t->foreignId('instrument_id')->nullable()->constrained('instruments');
            $t->string('strategy', 32);
            $t->string('setup_key', 120)->nullable();
            $t->string('side', 5)->nullable();
            $t->string('event', 40)->nullable();
            $t->string('step', 120)->nullable();
            $t->boolean('is_ready')->nullable();
            $t->string('ends', 8)->nullable();
            $t->string('timeframe', 4)->nullable();
            $t->dateTime('candle_at')->nullable();
            $t->dateTime('recorded_at');
            $t->string('title', 255);
            $t->text('body');
            $t->json('payload');
            $t->timestamps();
            $t->index(['setup_key', 'recorded_at']);
            $t->index(['strategy', 'market', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_setup_steps');
    }
};
