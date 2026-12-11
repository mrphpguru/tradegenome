<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The public strategy lab's visitor actions, wave 1 (doc 111 §3, §3.6): test requests + votes, "guess first"
 * predictions, "Would you take it?" answers and rule-step flags. Visitors are anonymous: `visitor` is a keyed hash of a
 * browser cookie, never an account, IP or name (a credit name only when the visitor types one). No trading data here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_test_requests', function (Blueprint $table) {
            $table->id();
            $table->string('url', 500)->unique();
            $table->string('credit_name', 40)->nullable();
            $table->char('visitor', 64)->index();
            $table->string('status', 12)->default('queued')->index();
            $table->unsignedInteger('votes')->default(0);
            $table->timestamps();
        });

        Schema::create('lab_request_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_test_request_id')->constrained('lab_test_requests')->cascadeOnDelete();
            $table->char('visitor', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['lab_test_request_id', 'visitor']);
        });

        Schema::create('lab_predictions', function (Blueprint $table) {
            $table->id();
            $table->string('strategy_key', 130);
            $table->char('visitor', 64);
            $table->boolean('holds_up');
            $table->string('win_band', 8)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['strategy_key', 'visitor']);
        });

        Schema::create('lab_challenge_answers', function (Blueprint $table) {
            $table->id();
            $table->string('replay_key', 180);
            $table->char('visitor', 64);
            $table->string('choice', 4);
            $table->timestamp('created_at')->nullable();
            $table->unique(['replay_key', 'visitor']);
        });

        Schema::create('lab_rule_flags', function (Blueprint $table) {
            $table->id();
            $table->string('strategy_key', 130)->index();
            $table->string('version', 20);
            $table->string('step', 10);
            $table->string('source_says', 600);
            $table->string('video_time', 10)->nullable();
            $table->string('credit_name', 40)->nullable();
            $table->char('visitor', 64);
            $table->string('status', 12)->default('review');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_rule_flags');
        Schema::dropIfExists('lab_challenge_answers');
        Schema::dropIfExists('lab_predictions');
        Schema::dropIfExists('lab_request_votes');
        Schema::dropIfExists('lab_test_requests');
    }
};
