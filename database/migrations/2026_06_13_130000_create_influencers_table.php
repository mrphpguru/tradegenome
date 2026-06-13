<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validation V2. The influencer registry — global reference data (no user_id). Raw
 * profile facts only; performance/scoring lives nowhere in this context's storage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('influencers', function (Blueprint $table) {
            $table->id();
            $table->string('handle', 64)->unique();
            $table->string('name');
            $table->string('platform', 32)->default('youtube');
            $table->string('channel_url')->nullable();
            $table->string('cadence_note')->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('influencers');
    }
};
