<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Market Data Platform · P1 (Storage plane). Put the canonical instrument id onto candles
 * (fixes C1 — candles keyed on a symbol string instead of an identity). Added NULLABLE so
 * the ~900k existing rows can be backfilled (market:identity-migrate), then enforced in a
 * later migration once parity is verified. `source_instrument_id` records which contract a
 * continuous-series bar was stitched from (futures provenance). No DB-level FK here, for
 * sqlite-test portability and to allow nullable backfill; the link is logical.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            $table->foreignId('instrument_id')->nullable()->after('id')->index();
            $table->foreignId('source_instrument_id')->nullable()->after('instrument_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            $table->dropColumn(['instrument_id', 'source_instrument_id']);
        });
    }
};
