<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public lab comments (doc 111 §3.2, owner 12 Dec 2026: "each trade has comments"): on a strategy page (entry_ms null) or
 * on one trade. Anonymous like the other lab tables: `visitor` is a keyed hash, never a user id, IP or account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_comments', function (Blueprint $table) {
            $table->id();
            $table->string('strategy_key', 130);
            $table->unsignedBigInteger('entry_ms')->nullable();
            $table->char('visitor', 64);
            $table->string('name', 40)->nullable();
            $table->string('body', 600);
            $table->string('status', 12)->default('shown');
            $table->unsignedInteger('helpful')->default(0);
            $table->unsignedInteger('reports')->default(0);
            $table->timestamps();
            $table->index(['strategy_key', 'entry_ms', 'status']);
        });

        Schema::create('lab_comment_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_comment_id')->constrained('lab_comments')->cascadeOnDelete();
            $table->char('visitor', 64);
            $table->string('kind', 10);
            $table->timestamps();
            $table->unique(['lab_comment_id', 'visitor', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_comment_marks');
        Schema::dropIfExists('lab_comments');
    }
};
