<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 18 (three sources, one truth), 27 Nov 2026.
 *
 * instrument_bars_raw: every broker's own final answer for a day, side by side, never overwritten by another broker
 * (the live instrument_bars keeps one row per minute and fills a refused window from another broker, so it cannot hold
 * two vendors). Filled after each close by market:settle-day.
 *
 * feed_reconciliation: per trading day, data type and series, how complete each broker was and how often it gave the
 * IDENTICAL value to the primary, field by field (market:reconcile). Proven equivalence is read from these rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instrument_bars_raw', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id');
            $table->string('granularity', 8);
            $table->string('provider', 16);
            $table->dateTime('ts_utc');
            $table->decimal('open', 20, 6);
            $table->decimal('high', 20, 6);
            $table->decimal('low', 20, 6);
            $table->decimal('close', 20, 6);
            $table->decimal('volume', 24, 6)->nullable();
            $table->unsignedBigInteger('open_interest')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->primary(['instrument_id', 'granularity', 'provider', 'ts_utc']);
            $table->index(['ts_utc']);
        });

        Schema::create('feed_reconciliation', function (Blueprint $table) {
            $table->id();
            $table->date('trade_date');
            $table->string('data_type', 16);          // bars | chains | quotes
            $table->string('scope', 96);              // instrument canonical key, or UNDERLYING:expiry
            $table->string('market', 8);              // NSE | BSE | MCX
            $table->string('provider', 16);
            $table->string('primary_provider', 16);
            $table->unsignedInteger('expected');      // minutes (or rows) the series should have
            $table->unsignedInteger('have');          // what this provider has
            $table->unsignedInteger('compared');      // minutes both this provider and the primary have
            $table->json('identical');                // field => count of compared values exactly equal
            $table->string('rule_version', 16);
            $table->timestamps();
            $table->unique(['trade_date', 'data_type', 'scope', 'provider'], 'feed_recon_unique');
            $table->index(['data_type', 'market', 'provider', 'trade_date'], 'feed_recon_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feed_reconciliation');
        Schema::dropIfExists('instrument_bars_raw');
    }
};
