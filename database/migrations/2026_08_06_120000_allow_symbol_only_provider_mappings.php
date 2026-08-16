<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `provider_instrument_map.provider_token` was NOT NULL, which quietly encoded "every provider
 * identifies an instrument by a token".
 *
 * That is false for most of the world. Fyers addresses `NSE:BANKNIFTY26AUGFUT`, a global vendor
 * addresses `AAPL` on `NASDAQ`, a crypto venue addresses `BTCUSDT`, and others use FIGI, ISIN or a
 * vendor series id. Those sources have no token to put in the column, so they could not be mapped
 * at all — the identifier column shape was deciding which providers were possible.
 *
 * The row now requires only that SOME identifier is present; which one is meaningful is the
 * adapter's business, since only it knows what its source expects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_instrument_map', function (Blueprint $table) {
            $table->string('provider_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Only reversible while every row still carries a token.
        Schema::table('provider_instrument_map', function (Blueprint $table) {
            $table->string('provider_token')->nullable(false)->change();
        });
    }
};
