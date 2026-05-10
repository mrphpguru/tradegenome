<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_reviews', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('strategy_execution_id')
                ->unique()
                ->constrained('strategy_executions')
                ->cascadeOnDelete();

            $table->foreignId('strategy_version_id')
                ->constrained('strategy_versions')
                ->restrictOnDelete();

            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();

            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->string('status', 16);
            $table->timestamp('first_submitted_at')->nullable();
            $table->timestamp('last_submitted_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('strategy_version_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_reviews');
    }
};
