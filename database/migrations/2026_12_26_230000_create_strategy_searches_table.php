<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Find a better version" (mockup 129, owner 26 Dec 2026): one row per search over a rule version's settings. Add-only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_version_id')->constrained()->cascadeOnDelete();  // the version it starts from
            $table->string('market', 20);
            $table->string('status', 12)->index();
            $table->json('plan');  // settings, values and dates as they were when it was started
            $table->json('result')->nullable();
            $table->unsignedInteger('tests')->default(0);
            $table->date('learn_from');
            $table->date('learn_to');
            $table->date('exam_from')->nullable();  // set once the hidden days were really used
            $table->date('exam_to')->nullable();
            $table->foreignId('saved_version_id')->nullable()->constrained('strategy_versions')->nullOnDelete();
            $table->string('error', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['strategy_version_id', 'market', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_searches');
    }
};
