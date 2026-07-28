<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 (docs/audit/2026-07-27-market-data-warehouse-audit.md, MF-23) — `IndexBreadthService`
 * computes advance/decline breadth live and discards it (audit-confirmed: derive-on-read only,
 * never stored). Beat #1 (Day) and Morning Brief need "today vs the last 20 sessions", which is
 * impossible without history. `snapshot_at` is UTC DATETIME (Phase 1/F2 discipline — every new
 * instant column in this warehouse is UTC from day one, no exceptions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('index_breadth_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('index_key', 32);              // NIFTY, BANKNIFTY, … (index_constituents.json keys)
            $table->dateTime('snapshot_at');               // UTC
            $table->unsignedSmallInteger('advances');
            $table->unsignedSmallInteger('declines');
            $table->unsignedSmallInteger('unchanged');
            $table->unsignedSmallInteger('quoted');         // may be < total — honest about coverage
            $table->unsignedSmallInteger('total');
            $table->timestamps();

            $table->unique(['index_key', 'snapshot_at'], 'index_breadth_snapshots_identity');
            $table->index(['index_key', 'snapshot_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('index_breadth_snapshots');
    }
};
