<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Concept lesson quizzes (doc 111 §10.17): each visitor's first answer per question, anonymous like the other lab tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_quiz_answers', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40);
            $table->unsignedTinyInteger('question');
            $table->char('visitor', 64);
            $table->unsignedTinyInteger('choice');
            $table->boolean('correct');
            $table->timestamp('created_at')->nullable();
            $table->unique(['slug', 'question', 'visitor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_quiz_answers');
    }
};
