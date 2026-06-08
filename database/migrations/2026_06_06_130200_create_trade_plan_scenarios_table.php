<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_plan_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Bullish / Bearish / NoTrade — the A/B/C branches of the plan.
            $table->string('type', 16);
            $table->text('conditions')->nullable();
            $table->decimal('entry', 20, 8)->nullable();
            $table->decimal('stop', 20, 8)->nullable();
            $table->decimal('target', 20, 8)->nullable();
            $table->decimal('planned_quantity', 20, 8)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('trade_plan_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_plan_scenarios');
    }
};
