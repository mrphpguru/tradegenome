<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reading memory — the ONLY new persistent state the Evidence Platform introduces.
 *
 * Append-only: a reading is never updated or deleted. The snapshot is stored verbatim rather than
 * as a pointer, because warehouse backfill can change history underneath a re-derivation and a
 * builder change would otherwise silently rewrite what the trader was actually shown.
 *
 * Stored readings double as the calibration corpus: observations restore from their facts, so old
 * readings can be re-signed under a new signature_version without recompiling from market data.
 * See docs/option-chain-int-analyst/EVIDENCE_PLATFORM.md §5, §9.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evidence_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Denormalised subject, so readings are queryable without unpacking the snapshot JSON.
            $table->string('subject_key', 96);
            $table->string('underlying', 32);
            $table->date('expiry_date');
            $table->decimal('strike', 16, 4);
            $table->string('right', 2);

            $table->json('snapshot');
            $table->string('evidence_version', 16);
            $table->string('signature_version', 16);
            $table->dateTime('read_at');
            $table->timestamps();

            // The baseline lookup: this user's latest reading of this subject.
            $table->index(['user_id', 'subject_key', 'read_at']);
            // The staleness sweep: which subjects this user read in a window.
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evidence_reads');
    }
};
