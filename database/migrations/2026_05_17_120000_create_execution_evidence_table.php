<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_evidence', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('strategy_execution_id')
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->foreignId('trade_leg_id')
                ->nullable()
                ->constrained('trade_legs')
                ->nullOnDelete();

            $table->string('category', 32);

            $table->string('disk', 32);
            $table->string('path', 512);
            $table->string('original_name', 255);
            $table->string('mime_type', 96);
            $table->unsignedInteger('size_bytes');

            $table->string('caption', 500)->nullable();
            $table->timestamp('captured_at');

            $table->timestamps();

            $table->index(['user_id', 'strategy_execution_id']);
            $table->index(['strategy_execution_id', 'captured_at']);
            $table->index('trade_leg_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_evidence');
    }
};
