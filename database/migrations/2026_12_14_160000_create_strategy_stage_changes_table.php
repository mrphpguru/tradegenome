<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Strategy control panel phase 2 (mockup 115, owner 14 Dec 2026): every stage decision on a rule version and market
// (paper, paused; later live alerts, one-click, auto), who and when. The newest row is the current stage; Sentinel
// reads it through `strategy:stages` and never writes here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('strategy_stage_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_version_id')->constrained('strategy_versions')->cascadeOnDelete();
            $table->string('market', 16);
            $table->string('stage', 16);
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['strategy_version_id', 'market', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('strategy_stage_changes');
    }
};
