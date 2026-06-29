<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Identity plane). A tradeable segment within an exchange
 * (NSE_CM, NSE_FO, BSE_CM, BSE_FO, MCX_FUT, …). Session hours live here so the trading
 * calendar and gap detection hang off the segment, not off hardcoded per-symbol logic.
 * Logical FK to exchanges (no DB constraint, for sqlite-test portability).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exchange_id')->index();
            $table->string('code', 24)->unique();         // NSE_CM, NSE_FO, MCX_FUT
            $table->string('name', 64);
            $table->string('kind', 16);                   // cash | futures | options | index
            $table->time('session_open')->nullable();     // default session window (exchange-local)
            $table->time('session_close')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_segments');
    }
};
