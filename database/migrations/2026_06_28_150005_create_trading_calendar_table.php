<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Identity plane). The keystone for gap detection: "missing"
 * is only meaningful relative to a trading calendar. One row per (exchange_segment, date)
 * declaring whether the market traded and its session window. Bootstrapped from observed
 * candle dates (D10), then maintained with a curated holiday list. Without this, the
 * platform can only see PARTIAL existing days, never a fully-missing session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trading_calendar', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exchange_segment_id')->index();
            $table->date('date');
            $table->boolean('is_trading_day')->default(true);
            $table->time('session_open')->nullable();
            $table->time('session_close')->nullable();
            $table->string('special_session', 24)->nullable(); // muhurat | half_day | ...
            $table->string('source', 24)->default('observed');  // observed | curated | provider
            $table->timestamps();

            $table->unique(['exchange_segment_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trading_calendar');
    }
};
