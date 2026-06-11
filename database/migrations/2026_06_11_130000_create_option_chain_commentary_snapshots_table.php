<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MD-3 Phase 2 commentary snapshots — a stored record of the commentary generated
 * against each capture, for replay + historical validation ("what was the read at
 * 10:30 vs what happened by close"). One row per instrument + capture.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_chain_commentary_snapshots', function (Blueprint $table) {
            $table->id();
            $table->string('instrument', 32);
            $table->date('trade_date');
            $table->foreignId('capture_id')->constrained('option_chain_captures')->cascadeOnDelete();
            $table->string('headline', 120);
            $table->text('summary');
            $table->unsignedTinyInteger('confidence');
            $table->smallInteger('bull_score');
            $table->smallInteger('bear_score');
            $table->timestamps();

            $table->unique(['instrument', 'capture_id']);
            $table->index(['instrument', 'trade_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_chain_commentary_snapshots');
    }
};
