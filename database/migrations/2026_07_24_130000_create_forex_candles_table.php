<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forex warehouse — a store SEPARATE from `market_candles` (Indian exchanges) but with an
 * IDENTICAL shape, so every candle reader / resampler / chart query can consume forex bars with
 * near-zero change. Holds global spot pairs (XAU/USD, …) sourced from TwelveData. Market facts
 * only, append-only, never purged.
 *
 * Deliberately its own table rather than a row in `market_candles`: forex has no Indian
 * InstrumentMaster identity, no exchange `Segment`, and a ~24×5 session — mixing it in would
 * break those closed invariants and confuse the capture-completeness scorer. `contract_expiry`
 * is a NOT-NULL '' (spot) so it participates in the idempotent unique key, same as market_candles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forex_candles', function (Blueprint $table) {
            $table->id();
            $table->string('instrument', 32);                 // 'XAUUSD'
            $table->unsignedBigInteger('instrument_id')->nullable();        // parity with market_candles (no forex identity yet)
            $table->unsignedBigInteger('source_instrument_id')->nullable(); // parity
            $table->string('segment', 16);                    // 'forex'
            $table->string('source', 32);                     // 'twelvedata'
            $table->string('granularity', 32);                // 'm1'
            $table->string('contract_expiry', 10)->default(''); // '' = spot
            $table->timestamp('ts');
            $table->decimal('open', 15, 4);
            $table->decimal('high', 15, 4);
            $table->decimal('low', 15, 4);
            $table->decimal('close', 15, 4);
            $table->unsignedBigInteger('volume')->nullable();
            $table->unsignedBigInteger('oi')->nullable();
            $table->timestamps();

            $table->unique(['instrument', 'granularity', 'source', 'contract_expiry', 'ts'], 'forex_candles_identity');
            $table->index(['instrument', 'granularity', 'ts']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forex_candles');
    }
};
