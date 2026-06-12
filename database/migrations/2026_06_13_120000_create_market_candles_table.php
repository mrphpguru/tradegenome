<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dataset Explorer — Phase 5. The canonical historical-candle store: raw exchange OHLCV
 * bars, append-only, NEVER purged (historical data is a strategic asset). It holds market
 * facts only — no analytics. Written exclusively by the candle ingest; read via
 * CandleReader → DatasetGateway. Identity columns mirror DatasetId (kind=candle).
 *
 * `contract_expiry` is a NOT-NULL string ('' = index spot / continuous) rather than a
 * nullable date, so it participates in the dedup unique key (MySQL treats NULLs as
 * distinct, which would defeat idempotent upserts for spot series). Indexed-column
 * lengths are capped so the unique key stays within MySQL's 3072-byte limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_candles', function (Blueprint $table) {
            $table->id();
            $table->string('instrument', 32);
            $table->string('segment', 16);
            $table->string('source', 32);
            $table->string('granularity', 32);
            $table->string('contract_expiry', 10)->default(''); // '' = spot/continuous; else YYYY-MM-DD
            $table->timestamp('ts');
            $table->decimal('open', 15, 4);
            $table->decimal('high', 15, 4);
            $table->decimal('low', 15, 4);
            $table->decimal('close', 15, 4);
            $table->unsignedBigInteger('volume')->nullable();
            $table->unsignedBigInteger('oi')->nullable();
            $table->timestamps();

            $table->unique(['instrument', 'granularity', 'source', 'contract_expiry', 'ts'], 'market_candles_identity');
            $table->index(['instrument', 'granularity', 'ts']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_candles');
    }
};
