<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MD-3 Phase 4C — OI pattern occurrences. Every captured frame is evaluated against a
 * rule library; each match is recorded here with its realized forward outcome, building
 * statistically validated historical evidence ("what usually happens when this OI
 * structure appears"). One row per instrument + capture + pattern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('option_chain_pattern_occurrences', function (Blueprint $table) {
            $table->id();
            $table->string('instrument', 32);
            $table->date('trade_date');
            $table->foreignId('capture_id')->constrained('option_chain_captures')->cascadeOnDelete();
            $table->dateTime('captured_at');
            $table->string('pattern_name', 48);
            $table->string('direction', 8);        // bull | bear | neutral
            $table->unsignedTinyInteger('confidence')->default(50);
            $table->decimal('ret_30m', 8, 2)->nullable();
            $table->decimal('ret_close', 8, 2)->nullable();
            $table->decimal('mfe', 8, 2)->nullable();
            $table->decimal('mae', 8, 2)->nullable();
            $table->string('result', 12);          // Correct | Incorrect | Flat | Pending | —
            $table->timestamps();

            $table->unique(['instrument', 'capture_id', 'pattern_name'], 'pattern_occurrence_unique');
            $table->index(['pattern_name', 'instrument']);
            $table->index(['instrument', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_chain_pattern_occurrences');
    }
};
