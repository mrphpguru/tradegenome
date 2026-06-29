<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acquisition Control Plane · sync_runs — every synchronization attempt is an auditable event.
 * This is the platform's operational history: what was fetched, written, what failed, how long it
 * took, for which (instrument, timeframe, provider). Append-only; never updated after finish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->index();
            $table->string('timeframe', 8);
            $table->string('provider', 32);
            $table->string('kind', 16);                        // backfill|daily|gap_repair|manual
            $table->timestamp('window_from')->nullable();
            $table->timestamp('window_to')->nullable();
            $table->unsignedInteger('rows_fetched')->default(0);
            $table->unsignedInteger('rows_inserted')->default(0);
            $table->unsignedInteger('rows_updated')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->string('status', 16);                      // ok|empty|error
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['instrument_id', 'timeframe', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
    }
};
