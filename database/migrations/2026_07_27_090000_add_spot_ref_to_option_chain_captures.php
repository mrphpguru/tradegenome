<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 (docs/audit/2026-07-27-market-data-warehouse-audit.md, MF-15) — stamp the cash/index
 * spot LTP on every option-chain capture, alongside the existing `future_ref`. Every primitive in
 * Primitive Layer v2 (spotPos, walls, concentration, max-pain distance) is currently measured
 * against the FUTURE, not spot — a 44-254 point offset on NIFTY the day this was found. Basis
 * (future_ref - spot_ref) is NOT stored: both raw facts are cheap to keep and basis is trivial to
 * derive on read, consistent with the project's derive-on-read discipline. Non-backfillable —
 * every capture before this column exists stays permanently basis-contaminated.
 *
 * Nullable + additive: commodities (GOLD/SILVER/CRUDEOIL/NATURALGAS) have no cash spot at all
 * (confirmed 2026-07-27 — future-only), so `spot_ref` stays NULL for every MCX capture by design,
 * not by omission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->decimal('spot_ref', 16, 4)->nullable()->after('future_ref');
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_captures', function (Blueprint $table) {
            $table->dropColumn('spot_ref');
        });
    }
};
