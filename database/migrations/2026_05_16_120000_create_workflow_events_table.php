<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase U-1: lightweight workflow instrumentation.
 *
 * Single events table that records a handful of meaningful trader moments
 * (lifecycle transitions, form failures, view+journal events). Used for
 * friction discovery — never surfaced as cross-user analytics, never sent
 * to third parties. See docs/WORKFLOW_INSTRUMENTATION.md for the privacy stance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_events', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('event_type', 64);
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();

            $table->json('context')->nullable();

            // sha256 of the laravel session id — lets us dedupe within a session
            // without storing the session id itself.
            $table->string('session_hash', 64)->nullable();

            $table->timestamp('happened_at');
            $table->timestamps();

            $table->index(['user_id', 'event_type', 'happened_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_events');
    }
};
