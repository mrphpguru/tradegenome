<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Identity plane). The top of the identity hierarchy:
 * Exchange → ExchangeSegment → Underlying → Instrument. Provider-independent reference
 * data — an exchange exists whether or not any broker is connected. Carries the timezone
 * and currency that make the platform genuinely multi-market (NSE/MCX/COMEX/CME/crypto).
 * See docs/api-work/P1_PLAN.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchanges', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();         // NSE, BSE, MCX, COMEX, CME, BINANCE
            $table->string('name', 64);
            $table->string('country', 2)->nullable();     // ISO-2, e.g. IN, US
            $table->string('timezone', 48)->default('Asia/Kolkata');
            $table->string('currency', 3)->default('INR'); // ISO-4217
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchanges');
    }
};
