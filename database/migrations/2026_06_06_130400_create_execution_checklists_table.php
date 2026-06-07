<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_checklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('strategy_execution_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The fixed pre-trade checklist (roadmap Phase 6). Readiness is
            // derived as the share of these that are true.
            $table->boolean('bias_confirmed')->default(false);
            $table->boolean('trend_confirmed')->default(false);
            $table->boolean('liquidity_identified')->default(false);
            $table->boolean('risk_calculated')->default(false);
            $table->boolean('position_size_valid')->default(false);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_checklists');
    }
};
