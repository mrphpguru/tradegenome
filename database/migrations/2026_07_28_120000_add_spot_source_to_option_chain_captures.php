<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provenance for the spot fact (2026-07-28). `spot_ref` is resolved through
 * SpotReferenceResolver's own provider priority, which is independent of the capture's `source` —
 * a Kotak-captured NIFTY board can legitimately carry a SmartAPI-supplied spot. Without this
 * column "which provider answered" is only recoverable by scraping logs, and the audit's own
 * provenance principle (MF-08: every fact row carries its provider) would be violated by the very
 * change that fixes MF-15.
 *
 * Additive + nullable: existing rows stay NULL, which reads correctly as "captured before spot
 * provenance was recorded".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->string('spot_source', 16)->nullable()->after('spot_ref');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropColumn('spot_source');
        });
    }
};
