<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 seed (docs/api-work/05_INDIAN_GLOBAL_IDENTITY_PLANE.md §1.1, D11) — the market_group
 * scoping column on `exchanges`. INDIAN today (NSE/BSE/MCX); GLOBAL slots in later (Forex/Crypto/
 * US equities) with zero schema change, per the D11 decision (single schema, no physical
 * duplication — see 03_OPEN_DECISIONS.md).
 *
 * Additive only; `exchanges` is currently 0 rows (audit F3), so there is nothing to backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchanges', function (Blueprint $table) {
            $table->string('market_group', 16)->default('INDIAN')->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('exchanges', function (Blueprint $table) {
            $table->dropColumn('market_group');
        });
    }
};
