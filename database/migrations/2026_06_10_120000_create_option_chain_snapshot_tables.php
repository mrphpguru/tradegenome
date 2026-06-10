<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MD-2 Option-chain snapshots — the market-data warehouse for derivatives OI.
 * Global reference data (NOT user-scoped, like instrument_master). Stores the RAW
 * per-strike CE/PE OI/LTP/volume at each capture; PCR, ΔOI, buildup and max-pain
 * are derived on read. Header (one per underlying+expiry+time) + strike rows.
 * Permanent archive — no deletion; partition by month later if volume demands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_chain_captures', function (Blueprint $table) {
            $table->id();
            $table->string('underlying', 32);            // NATURALGAS / NIFTY / SENSEX …
            $table->string('exchange', 16);              // mcx_fo / nse_fo / bse_fo
            $table->date('expiry_date');
            $table->dateTime('captured_at');
            $table->decimal('future_ref', 16, 4)->nullable(); // front-future LTP used to locate ATM
            $table->decimal('atm_strike', 16, 4)->nullable();
            $table->unsignedSmallInteger('leg_count')->default(0);
            $table->string('status', 12)->default('ok'); // ok | partial | failed
            $table->string('source', 12)->default('kotak'); // kotak (intraday) | bhavcopy (EOD)
            $table->timestamps();

            $table->index(['underlying', 'expiry_date', 'captured_at']);
            $table->index('captured_at');
            // One capture per underlying+expiry+source at a given instant (idempotent re-runs).
            $table->unique(['underlying', 'expiry_date', 'captured_at', 'source'], 'capture_unique');
        });

        Schema::create('option_chain_strikes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('capture_id')->constrained('option_chain_captures')->cascadeOnDelete();
            $table->decimal('strike', 16, 4);
            $table->unsignedBigInteger('ce_oi')->default(0);
            $table->decimal('ce_ltp', 16, 4)->nullable();
            $table->unsignedBigInteger('ce_volume')->default(0);
            $table->unsignedBigInteger('pe_oi')->default(0);
            $table->decimal('pe_ltp', 16, 4)->nullable();
            $table->unsignedBigInteger('pe_volume')->default(0);

            $table->index(['capture_id', 'strike']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_chain_strikes');
        Schema::dropIfExists('option_chain_captures');
    }
};
