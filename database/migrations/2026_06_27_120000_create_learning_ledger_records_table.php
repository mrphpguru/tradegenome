<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Trader Learning Ledger (Pillar 1, docs/PILLAR_1_TRADER_LEARNING_LEDGER.md) — the
 * append-only, immutable record written when a study's Thesis-vs-Reality verdict (Phase 3A) is
 * committed. One record per locked study: the declared thesis joined to the realized outcome.
 * Nothing here is invented — declared fields come from the immutable thesis, actuals from existing
 * engine outputs. A few actuals are denormalised onto columns for Pillar-1 aggregation
 * (calibration / edge profile / read accuracy); the full graded verdict is kept as JSON for audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_ledger_records', function (Blueprint $table) {
            $table->id();
            // One immutable record per locked study.
            $table->foreignId('strategy_definition_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('strategy_thesis_id')->constrained('strategy_theses')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Denormalised for the standing aggregates (§§3–5).
            $table->string('edge_thesis', 32);                 // EdgeThesis
            $table->string('overall', 16);                     // DeployVerdict
            $table->unsignedTinyInteger('confidence_before');   // declared 1–10
            $table->unsignedTinyInteger('confidence_after')->nullable(); // reality 1–10 (null if low sample)
            $table->integer('trade_count');
            $table->decimal('net_return_pct', 12, 2)->nullable();
            $table->decimal('win_rate_pct', 6, 2)->nullable();
            $table->decimal('profit_factor', 10, 2)->nullable();

            // Full immutable snapshot for traceability ("why did TradeGenome say this?").
            $table->json('declared');  // the locked thesis at grade time
            $table->json('actual');    // realized actuals from the verdict
            $table->json('rows');      // every graded VerdictRow

            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->index('user_id');
            $table->index('edge_thesis');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_ledger_records');
    }
};
