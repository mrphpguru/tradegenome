<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The front-future's OI alongside its LTP (future_ref). Enables proper underlying
 * OI-buildup classification (Δprice × ΔOI) on read — futures price + futures OI is
 * the canonical buildup signal, distinct from per-strike option OI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->unsignedBigInteger('future_oi')->nullable()->after('future_ref');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropColumn('future_oi');
        });
    }
};
