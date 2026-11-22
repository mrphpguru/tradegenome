<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Volume as a decimal (api-work 14 P3): a CoinDCX minute trades fractional contracts (gold up to 3 decimals), which a
 * whole-number column would silently truncate — and the store must answer exactly as Sentinel's own copy
 * (sentinel_raw_candles.volume is DECIMAL(24,6)). Indian whole-number volumes are unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instrument_bars', function (Blueprint $table) {
            $table->decimal('volume', 24, 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('instrument_bars', function (Blueprint $table) {
            $table->unsignedBigInteger('volume')->nullable()->change();
        });
    }
};
