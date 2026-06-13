<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validation V2. Manual-entry influencer calls (Mode B) — **raw call facts only**. There
 * are deliberately NO outcome/score/regime/MFE/MAE/result columns: those are derived later
 * by the (separate) scoring services, never stored here. `source_url` is required (every
 * call must cite its origin). Future-proofed with call_type / confidence_note /
 * metadata_json so "Watch", "Educational", "Live Trade" etc. fit without a migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencer_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('influencer_id')->constrained('influencers')->cascadeOnDelete();
            $table->string('instrument', 32);
            $table->string('direction', 8);            // bull | bear
            $table->decimal('entry_zone', 15, 4)->nullable();
            $table->decimal('target', 15, 4)->nullable();
            $table->decimal('stop', 15, 4)->nullable();
            $table->string('timeframe', 16);
            $table->timestamp('called_at');
            $table->string('source_url');              // REQUIRED — every call cites its origin
            $table->string('call_type', 24)->default('trade');
            $table->text('confidence_note')->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->index(['influencer_id', 'called_at']);
            $table->index('instrument');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencer_calls');
    }
};
