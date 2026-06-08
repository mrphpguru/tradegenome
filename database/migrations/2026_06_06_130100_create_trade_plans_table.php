<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_preparation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Optional link to the strategy this plan intends to deploy.
            $table->foreignId('strategy_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('symbol', 32);
            $table->string('market', 16)->nullable();
            $table->string('bias', 16)->nullable();
            $table->unsignedTinyInteger('conviction')->nullable();
            // Key levels read off the chart pre-market (manual now, feed later).
            $table->decimal('support', 20, 8)->nullable();
            $table->decimal('resistance', 20, 8)->nullable();
            $table->decimal('prev_day_high', 20, 8)->nullable();
            $table->decimal('prev_day_low', 20, 8)->nullable();
            $table->decimal('weekly_high', 20, 8)->nullable();
            $table->decimal('weekly_low', 20, 8)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('daily_preparation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_plans');
    }
};
