<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's lab stats (doc 111 §10.15, owner 13 Dec 2026): counts only. A day's distinct visitors are kept as the same
 * keyed hash the lab already uses (never an IP, account or name) and only for counting; views, link previews and shares
 * are plain daily counters per page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('metric', 30);
            $table->string('subject', 130)->default('');
            $table->unsignedInteger('count')->default(0);
            $table->unique(['day', 'metric', 'subject']);
        });

        Schema::create('lab_daily_visitors', function (Blueprint $table) {
            $table->date('day');
            $table->char('visitor', 64);
            $table->primary(['day', 'visitor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_daily_visitors');
        Schema::dropIfExists('lab_daily_stats');
    }
};
