<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data Quality · data_gaps — the persistent registry of missing trading sessions per sync unit.
 * A gap is a calendar trading day (within the synced range) that has no candle data for the
 * instrument/timeframe. Detected by market:gap-scan (calendar vs stored), repaired by
 * market:gap-repair. Status records whether a gap is open, being repaired, filled, or unfillable
 * (the source genuinely has no data — e.g. SmartAPI history-depth limit). Day-grained.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_gaps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->index();
            $table->string('timeframe', 8);
            $table->string('provider', 32);
            $table->date('gap_date');
            $table->string('reason', 24)->default('missing_session'); // missing_session
            $table->string('status', 16)->default('open');            // open|repairing|filled|unfillable
            $table->unsignedInteger('expected_bars')->nullable();
            $table->unsignedInteger('actual_bars')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['instrument_id', 'timeframe', 'provider', 'gap_date'], 'data_gap_unit_day');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_gaps');
    }
};
