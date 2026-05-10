<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_review_versions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('execution_review_id')
                ->constrained('execution_reviews')
                ->cascadeOnDelete();

            $table->unsignedInteger('version_number');

            $table->string('followed_plan', 24)->nullable();
            $table->string('would_repeat_setup', 24)->nullable();

            $table->unsignedTinyInteger('confidence_before_trade')->nullable();
            $table->unsignedTinyInteger('confidence_after_trade')->nullable();
            $table->unsignedTinyInteger('execution_quality_score')->nullable();
            $table->unsignedTinyInteger('discipline_score')->nullable();

            $table->string('dominant_emotion', 32)->nullable();
            $table->unsignedTinyInteger('emotion_intensity')->nullable();

            $table->string('biggest_mistake_type', 40)->nullable();
            $table->string('biggest_strength_type', 40)->nullable();

            $table->json('signal_responses')->nullable();

            $table->text('biggest_mistake')->nullable();
            $table->text('biggest_strength')->nullable();
            $table->text('lesson_learned')->nullable();
            $table->text('improvement_intent')->nullable();
            $table->text('freeform_reflection')->nullable();

            $table->timestamp('submitted_at');

            $table->timestamps();

            $table->unique(['execution_review_id', 'version_number'], 'exec_review_version_unique');
        });

        Schema::table('execution_reviews', function (Blueprint $table) {
            $table->foreign('current_version_id')
                ->references('id')
                ->on('execution_review_versions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('execution_reviews', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']);
        });

        Schema::dropIfExists('execution_review_versions');
    }
};
