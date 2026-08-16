<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The research cursor: which market instant a session is examining.
 *
 * This table holds TIME, never market data. There is exactly one `cursor_utc` per context and
 * every venue's state is derived from it, so NSE being closed and MCX open at the same instant is
 * a question answered from the cursor rather than a second clock stored alongside it.
 *
 * `version` exists so two windows driving one context cannot silently overwrite each other —
 * the loser gets StaleContextVersion instead of a cursor that jumped.
 *
 * Deliberately absent: any candle, quote, option or snapshot column. PointInTimeMarketData reads
 * the canonical stores at this cursor; duplicating data here would create the second market-data
 * path the architecture forbids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_contexts', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 16);                 // ContextMode: live | replay
            $table->dateTime('cursor_utc');             // THE instant. Always UTC.
            $table->string('universe', 32);             // exchange_segments.code driving calendar steps
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['mode', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_contexts');
    }
};
