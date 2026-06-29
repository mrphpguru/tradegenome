<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Identity plane). The canonical, broker-independent instrument
 * — the universal join key for the whole platform (everything references instruments.id,
 * never a broker token). A "Contract" is just an Instrument whose kind ∈ {future, option}
 * (dated/strike) — no separate contracts table. A continuous future is a first-class
 * instrument (kind=continuous_future) whose candles are derived.
 *
 * `canonical_key` is a NOT-NULL explicit identity string (e.g. "NSE_FO|NIFTY|spot",
 * "MCX_FUT|CRUDEOIL|2026-07-20") so uniqueness is stable — MySQL treats NULLs as distinct,
 * which would defeat idempotent upserts across the nullable expiry/strike/option_type
 * columns (same lesson as market_candles.contract_expiry='').
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instruments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('underlying_id')->nullable()->index();
            $table->foreignId('exchange_segment_id')->index();
            $table->string('kind', 24);                   // index|equity|spot|future|option|continuous_future|currency|crypto
            $table->string('symbol', 96);                 // canonical: NIFTY, CRUDEOIL!1, CRUDEOIL20JUL26FUT
            $table->string('canonical_key', 160)->unique();
            $table->string('display_name', 128)->nullable();
            $table->date('expiry_date')->nullable();      // future/option only
            $table->decimal('strike', 16, 4)->nullable(); // option only
            $table->string('option_type', 4)->nullable(); // CE / PE
            $table->unsignedInteger('lot_size')->nullable();
            $table->decimal('tick_size', 12, 4)->nullable();
            $table->string('roll_rule', 32)->nullable();  // continuous_future: provider_native|days_before_expiry|...
            $table->string('adjustment', 24)->nullable(); // continuous_future: none|back_adjust_ratio|back_adjust_difference
            $table->date('first_seen')->nullable();
            $table->date('last_seen')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->index(['underlying_id', 'kind', 'expiry_date'], 'instruments_contract_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instruments');
    }
};
