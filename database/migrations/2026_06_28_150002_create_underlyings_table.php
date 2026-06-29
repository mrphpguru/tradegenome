<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Identity plane). The abstract market a trader thinks in:
 * NIFTY, BANKNIFTY, CRUDEOIL, GOLD, RELIANCE, BTCUSD. An Underlying groups its concrete
 * instruments (index-spot, the dated futures contracts, options, the continuous series).
 * Provider-independent. Logical FK to exchange_segments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('underlyings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exchange_segment_id')->index();
            $table->string('symbol', 64);                 // NIFTY, CRUDEOIL
            $table->string('name', 96)->nullable();
            $table->string('asset_class', 16);            // index | commodity | equity | currency | crypto
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->unique(['exchange_segment_id', 'symbol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('underlyings');
    }
};
