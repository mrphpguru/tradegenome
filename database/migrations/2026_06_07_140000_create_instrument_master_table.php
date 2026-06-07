<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MD-1 Unified Instrument Master — the broker-independent instrument registry that
 * everything else references by id (never by raw broker token). Populated from a
 * provider's scrip master (SmartAPI's is public, no key). Options live here too
 * (no separate option_contracts table — see marketdataarchitecture.md reconciliation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instrument_master', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);                 // 'smartapi' (the scrip-master provider)
            $table->string('exchange', 16);               // exch_seg: NSE, NFO, BSE, BFO, MCX
            $table->string('instrument_token', 32);       // broker token — never referenced outside the MD layer
            $table->string('symbol', 64);                 // trading symbol, e.g. RELIANCE-EQ / NIFTY29MAY2423500CE
            $table->string('name', 64)->nullable();       // underlying, e.g. NIFTY / RELIANCE
            $table->string('instrument_type', 16)->nullable(); // EQ / OPTIDX / FUTSTK / OPTFUT …
            $table->date('expiry_date')->nullable();
            $table->decimal('strike_price', 16, 4)->nullable(); // de-scaled to rupees
            $table->string('option_type', 4)->nullable(); // CE / PE
            $table->unsignedInteger('lot_size')->nullable();
            $table->decimal('tick_size', 12, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            // Upsert key — one row per token per exchange per source.
            $table->unique(['source', 'exchange', 'instrument_token']);
            // Resolution paths: by trading symbol, and by option coordinates.
            $table->index(['exchange', 'symbol']);
            $table->index(['name', 'expiry_date', 'strike_price', 'option_type'], 'instrument_option_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instrument_master');
    }
};
