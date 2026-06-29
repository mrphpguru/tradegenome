<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acquisition Control Plane · watch_set — the configuration that tells the platform WHAT to
 * collect and HOW. One row per (instrument, timeframe, provider) sync unit. Adding Gold /
 * Silver / Sensex / Henry Hub is a row here, never a code change. Exchange + segment are NOT
 * duplicated — they derive from instrument_id via the identity hierarchy (single source of
 * identity). The acquisition engine reads only this table to decide its work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watch_set', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instrument_id')->index();      // → instruments (carries segment → exchange)
            $table->string('provider', 32);                   // preferred source: smartapi|kotak|bhavcopy|csv|…
            $table->string('timeframe', 8);                   // m1|m5|d1|…
            $table->unsignedSmallInteger('history_years')->default(5); // backfill depth target
            $table->string('sync_frequency', 16)->default('daily');    // daily|intraday|manual
            $table->unsignedSmallInteger('overlap_days')->default(2);  // re-pull overlap (idempotent insurance)
            $table->unsignedInteger('priority')->default(100);         // lower = synced first
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->unique(['instrument_id', 'timeframe', 'provider'], 'watch_set_unit');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watch_set');
    }
};
