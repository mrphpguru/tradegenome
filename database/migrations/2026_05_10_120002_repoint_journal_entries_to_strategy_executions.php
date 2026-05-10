<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Destroy + recreate journal_entries with strategy_execution_id parent.
 *
 * Per the fresh-cutover decision (H), existing journal data is dev/test only —
 * no backfill needed. Same fields, only the parent FK changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('journal_entries');

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();

            $table->foreignId('strategy_execution_id')
                ->unique()
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->string('setup_type', 32)->nullable();
            $table->unsignedTinyInteger('confidence_rating')->nullable();
            $table->string('emotion_before', 32)->nullable();
            $table->string('emotion_after', 32)->nullable();

            $table->text('execution_notes')->nullable();
            $table->text('mistakes')->nullable();
            $table->text('lessons')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_id')->unique()->constrained('trades')->cascadeOnDelete();
            $table->string('setup_type', 32)->nullable();
            $table->unsignedTinyInteger('confidence_rating')->nullable();
            $table->string('emotion_before', 32)->nullable();
            $table->string('emotion_after', 32)->nullable();
            $table->text('execution_notes')->nullable();
            $table->text('mistakes')->nullable();
            $table->text('lessons')->nullable();
            $table->timestamps();
        });
    }
};
