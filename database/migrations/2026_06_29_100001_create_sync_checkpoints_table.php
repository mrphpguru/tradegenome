<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acquisition Control Plane · sync_checkpoints — the SINGLE SOURCE OF TRUTH for synchronization
 * progress. Progress is NEVER inferred from MAX(ts); it is persisted here. One row per sync unit
 * (instrument, timeframe, provider). Answers: where sync stopped (last_synced_ts), how far back it
 * has reached (backfilled_from), when (last_run_at), why (status + last_error), for which provider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_checkpoints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->index();
            $table->string('timeframe', 8);
            $table->string('provider', 32);
            $table->timestamp('last_synced_ts')->nullable();   // high-water mark actually stored
            $table->timestamp('backfilled_from')->nullable();  // low-water mark reached
            $table->timestamp('last_run_at')->nullable();
            $table->string('status', 16)->default('idle');     // idle|running|ok|error
            $table->string('last_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['instrument_id', 'timeframe', 'provider'], 'sync_checkpoint_unit');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_checkpoints');
    }
};
