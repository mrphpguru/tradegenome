<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The monthly face-off (doc 111 §3, §10.19): each visitor's one pick per pair and round, anonymous like the other lab tables. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_faceoff_picks', function (Blueprint $table) {
            $table->id();
            $table->char('round', 10);
            $table->string('pair', 40);
            $table->char('visitor', 64);
            $table->char('pick', 1);
            $table->timestamp('created_at')->nullable();
            $table->unique(['round', 'pair', 'visitor']);
            $table->index(['round', 'pair']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_faceoff_picks');
    }
};
