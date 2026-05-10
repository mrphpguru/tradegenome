<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_insights', function (Blueprint $table) {
            $table->id();

            $table->foreignId('strategy_execution_id')
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->string('analysis_type', 32);
            $table->string('model', 64);
            $table->string('prompt_version', 16);

            $table->json('response');

            $table->decimal('confidence', 5, 2)->nullable();
            $table->decimal('cost_usd',   8, 4)->nullable();

            $table->timestamp('generated_at');

            $table->timestamps();

            $table->index(
                ['strategy_execution_id', 'analysis_type', 'generated_at'],
                'ai_insights_exec_type_at_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_insights');
    }
};
